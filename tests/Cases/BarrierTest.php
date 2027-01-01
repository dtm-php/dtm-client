<?php

declare(strict_types=1);
/**
 * This file is part of DTM-PHP.
 *
 * @license  https://github.com/dtm-php/dtm-client/blob/master/LICENSE
 */
namespace DtmClientTest\Cases;

use DtmClient\Barrier;
use DtmClient\Constants\DbType;
use DtmClient\Constants\Operation;
use DtmClient\Constants\Protocol;
use DtmClient\Constants\TransType;
use DtmClient\DbBarrier;
use DtmClient\DbTransaction\DBTransactionInterface;
use DtmClient\Exception\FailureException;
use DtmClient\MySqlBarrier;
use DtmClient\TransContext;
use Hyperf\Contract\ConfigInterface;

class BarrierTest extends AbstractTestCase
{
    public function testCall()
    {
        $configInterface = $this->createMock(ConfigInterface::class);
        $configInterface->method('get')->willReturn(DbType::MySQL);

        $mySqlBarrier = $this->createMock(MySqlBarrier::class);
        $mySqlBarrier->method('call')->willReturn(true);
        $dbBarrier = $this->createMock(DbBarrier::class);

        $barrier = new Barrier($configInterface, $mySqlBarrier, $dbBarrier);
        $this->assertTrue($barrier->call(function () {
            return true;
        }));
    }

    public function testCallWithExplicitDbType()
    {
        $configInterface = $this->createMock(ConfigInterface::class);
        $configInterface->method('get')->willReturn(DbType::MySQL);

        $mySqlBarrier = $this->createMock(MySqlBarrier::class);
        $dbBarrier = $this->createMock(DbBarrier::class);
        $dbBarrier->expects($this->once())->method('call')->willReturn(false);

        $barrier = new Barrier($configInterface, $mySqlBarrier, $dbBarrier);
        $this->assertFalse($barrier->call(function () {
            return true;
        }, DbType::DB));
    }

    public function testBarrierFrom()
    {
        $configInterface = $this->createMock(ConfigInterface::class);
        $configInterface->method('get')->willReturn(Protocol::GRPC);

        $mySqlBarrier = $this->createMock(MySqlBarrier::class);
        $dbBarrier = $this->createMock(DbBarrier::class);

        $barrier = new Barrier($configInterface, $mySqlBarrier, $dbBarrier);
        $barrier->barrierFrom(TransType::TCC, 'gid', 'branchId', 'try', 'phase2Url', 'testDtm');

        $this->assertSame([
            'trans_type' => 'tcc',
            'gid' => 'gid',
            'branch_id' => 'branchId',
            'op' => 'try',
            'phase2_url' => 'phase2Url',
            'dtm' => 'testDtm',
        ], TransContext::toArray());
    }

    public function testMySqlBarrierQueryPreparedThrowsFailureOnAssocRollback()
    {
        $dbTrans = \Mockery::mock(DBTransactionInterface::class);
        $dbTrans->shouldReceive('execute')->once()->andReturn(1);
        $dbTrans->shouldReceive('query')->once()->andReturn([['reason' => Operation::ROLLBACK]]);

        $barrier = new MySqlBarrier($dbTrans);
        $this->expectException(FailureException::class);
        $barrier->queryPrepared(TransType::MSG, 'gid-assoc-rollback');
    }

    public function testMySqlBarrierQueryPreparedReturnsTrueOnAssocMsg()
    {
        $dbTrans = \Mockery::mock(DBTransactionInterface::class);
        $dbTrans->shouldReceive('execute')->once()->andReturn(0);
        $dbTrans->shouldReceive('query')->once()->andReturn([['reason' => TransType::MSG]]);

        $barrier = new MySqlBarrier($dbTrans);
        $this->assertTrue($barrier->queryPrepared(TransType::MSG, 'gid-assoc-ok'));
    }

    public function testMySqlBarrierQueryPreparedThrowsFailureOnEmptyResult()
    {
        $dbTrans = \Mockery::mock(DBTransactionInterface::class);
        $dbTrans->shouldReceive('execute')->once()->andReturn(0);
        $dbTrans->shouldReceive('query')->once()->andReturn([]);

        $barrier = new MySqlBarrier($dbTrans);
        $this->expectException(FailureException::class);
        $barrier->queryPrepared(TransType::MSG, 'gid-empty');
    }

    public function testBarrierFromRejectsControlCharactersWithoutSilentMutation()
    {
        $configInterface = $this->createMock(ConfigInterface::class);
        $configInterface->method('get')->willReturn(Protocol::HTTP);

        $barrier = new Barrier(
            $configInterface,
            $this->createMock(MySqlBarrier::class),
            $this->createMock(DbBarrier::class)
        );

        $this->expectException(\DtmClient\Exception\DtmException::class);
        $barrier->barrierFrom(TransType::TCC, "gid\r\ninjected", '01', 'try');
    }
}
