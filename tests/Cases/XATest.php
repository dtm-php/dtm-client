<?php

namespace DtmClientTest\Cases;

use DtmClient\Api\ApiInterface;
use DtmClient\Api\RequestBranch;
use DtmClient\Barrier;
use DtmClient\BranchIdGeneratorInterface;
use DtmClient\Config\HyperfDatabaseConfig;
use DtmClient\Constants\Branch;
use DtmClient\Constants\DbType;
use DtmClient\Constants\Operation;
use DtmClient\Constants\Protocol;
use DtmClient\Constants\TransType;
use DtmClient\DBSpecial\DBSpecialFactory;
use DtmClient\DBSpecial\MySqlDBSpecial;
use DtmClient\DbTransaction\DBTransactionInterface;
use DtmClient\DtmImp;
use DtmClient\Exception\InvalidArgumentException;
use DtmClient\Grpc\Message\DtmRequest;
use DtmClient\TransContext;
use DtmClient\XA;
use Hyperf\Contract\ConfigInterface;
use Psr\Container\ContainerInterface;
use RuntimeException;

class XATest extends AbstractTestCase
{
    public function testLocalTransaction()
    {
        $api = \Mockery::mock(ApiInterface::class);
        $barrier = \Mockery::mock(Barrier::class);
        $branchIdGenerator = \Mockery::mock(BranchIdGeneratorInterface::class);
        $dtmImp = \Mockery::mock(DtmImp::class);
        $dbTransaction = \Mockery::mock(DBTransactionInterface::class);

        $dtmImp->shouldReceive('xaHandlePhase2')->andReturnUsing(function () {
            TransContext::set(static::class . '.xaHandlePhase2', 1);
            return true;
        });

        $api->shouldReceive('getProtocol')->andReturn(Protocol::HTTP);
        $api->shouldReceive('registerBranch')->andReturn(true);

        $xa = new XA($api, $barrier, $branchIdGenerator, $dtmImp, $dbTransaction);

        TransContext::setOp(Branch::BranchCommit);
        $xa->localTransaction(function () {
            TransContext::set(static::class . '.localTransaction', 1);
        });
        $this->assertEquals(1, TransContext::get(static::class . '.xaHandlePhase2'));
        $this->assertEquals(null, TransContext::get(static::class . '.localTransaction'));
        $this->cleanTransContext();


        $dtmImp->shouldReceive('xaHandleLocalTrans')->andReturnUsing(function ($callback) {
            $callback();
            TransContext::set(static::class . '.localTransaction', 1);
        });

        $xa->localTransaction(function () {
            TransContext::set(static::class . '.localTransaction', 1);
        });

        $this->assertEquals(1, TransContext::get(static::class . '.localTransaction'));
        $this->assertEquals('', TransContext::get(static::class . '.xaHandlePhase2'));
        $this->cleanTransContext();
    }

    public function testCallBranchUseHttp()
    {
        $api = \Mockery::mock(ApiInterface::class);
        $barrier = \Mockery::mock(Barrier::class);
        $branchIdGenerator = \Mockery::mock(BranchIdGeneratorInterface::class);
        $dtmImp = \Mockery::mock(DtmImp::class);
        $dbTransaction = \Mockery::mock(DBTransactionInterface::class);

        $api->shouldReceive('getProtocol')->andReturn(Protocol::HTTP);
        $api->shouldReceive('transRequestBranch')->andReturnUsing(function ($data) {
            TransContext::set(static::class . '.testCallBranchUseHttp', $data);
        });

        $branchIdGenerator->shouldReceive('generateSubBranchId')->andReturn('testSubBranchId');

        $xa = new XA($api, $barrier, $branchIdGenerator, $dtmImp, $dbTransaction);

        $xa->callBranch('/test', ['test' => 'test']);

        $requestBranch = new RequestBranch();
        $requestBranch->body = ['test' => 'test'];
        $requestBranch->url = '/test';
        $requestBranch->phase2Url = '/test';
        $requestBranch->op = Operation::ACTION;
        $requestBranch->method = 'POST';
        $requestBranch->branchId = 'testSubBranchId';
        $requestBranch->branchHeaders = TransContext::getBranchHeaders();
        $this->assertEquals($requestBranch, TransContext::get(static::class . '.testCallBranchUseHttp'));
        $this->cleanTransContext();
    }

    public function testCallBranchUseJsonRpcHttp()
    {
        $api = \Mockery::mock(ApiInterface::class);
        $barrier = \Mockery::mock(Barrier::class);
        $branchIdGenerator = \Mockery::mock(BranchIdGeneratorInterface::class);
        $dtmImp = \Mockery::mock(DtmImp::class);
        $dbTransaction = \Mockery::mock(DBTransactionInterface::class);

        $api->shouldReceive('getProtocol')->andReturn(Protocol::JSONRPC_HTTP);
        $api->shouldReceive('transRequestBranch')->andReturnUsing(function ($data) {
            TransContext::set(static::class . '.testCallBranchUseHttp', $data);
        });

        $branchIdGenerator->shouldReceive('generateSubBranchId')->andReturn('testSubBranchId');

        $xa = new XA($api, $barrier, $branchIdGenerator, $dtmImp, $dbTransaction);

        $xa->callBranch('/test', ['test' => 'test']);

        $requestBranch = new RequestBranch();
        $requestBranch->body = ['test' => 'test'];
        $requestBranch->url = '/test';
        $requestBranch->phase2Url = '/test';
        $requestBranch->op = Operation::ACTION;
        $requestBranch->method = 'POST';
        $requestBranch->branchId = 'testSubBranchId';
        $requestBranch->branchHeaders = TransContext::getBranchHeaders();
        $this->assertEquals($requestBranch, TransContext::get(static::class . '.testCallBranchUseHttp'));
        $this->cleanTransContext();
    }

    public function testCallBranchUseGrpc()
    {
        $api = \Mockery::mock(ApiInterface::class);
        $barrier = \Mockery::mock(Barrier::class);
        $branchIdGenerator = \Mockery::mock(BranchIdGeneratorInterface::class);
        $dtmImp = \Mockery::mock(DtmImp::class);
        $dbTransaction = \Mockery::mock(DBTransactionInterface::class);

        $api->shouldReceive('getProtocol')->andReturn(Protocol::GRPC);
        $api->shouldReceive('transRequestBranch')->andReturnUsing(function ($data) {
            TransContext::set(static::class . '.testCallBranchUseHttp', $data);
        });

        $dtmRequest = new DtmRequest();
        $dtmRequest->setCustomedData(json_encode(['test' => 'test']));
        $branchIdGenerator->shouldReceive('generateSubBranchId')->andReturn('testSubBranchId');

        $xa = new XA($api, $barrier, $branchIdGenerator, $dtmImp, $dbTransaction);

        $xa->callBranch('/test', $dtmRequest, ['test' => 'test1']);

        $requestBranch = new RequestBranch();
        $requestBranch->url = '/test';
        $requestBranch->phase2Url = '/test';
        $requestBranch->op = Operation::ACTION;
        $requestBranch->grpcDeserialize = ['test' => 'test1'];
        $requestBranch->grpcArgument = $dtmRequest;
        $requestBranch->grpcMetadata = [
            'dtm-gid' => TransContext::getGid(),
            'dtm-trans_type' => TransType::XA,
            'dtm-branch_id' => 'testSubBranchId',
            'dtm-op' => Operation::ACTION,
            'dtm-dtm' => TransContext::getDtm(),
            'dtm-phase2_url' => '/test',
            'dtm-url' => '/test',
        ];
        $this->assertEquals($requestBranch, TransContext::get(static::class . '.testCallBranchUseHttp'));
        $this->cleanTransContext();
    }

    public function testGlobalTransaction()
    {
        $api = \Mockery::mock(ApiInterface::class);
        $barrier = \Mockery::mock(Barrier::class);
        $branchIdGenerator = \Mockery::mock(BranchIdGeneratorInterface::class);
        $dtmImp = \Mockery::mock(DtmImp::class);
        $dbTransaction = \Mockery::mock(DBTransactionInterface::class);

        $api->shouldReceive('prepare')->andReturnTrue();
        $api->shouldReceive('submit')->andReturnTrue();
        $api->shouldReceive('abort')->andReturnTrue();

        $xa = new XA($api, $barrier, $branchIdGenerator, $dtmImp, $dbTransaction);

        $xa->globalTransaction('testGid', function () {
            TransContext::set(static::class . '.globalTransaction', 1);
        });
        $this->assertEquals(1,  TransContext::get(static::class . '.globalTransaction'));
        $this->assertEquals(Operation::ACTION,  TransContext::getOp());
        $this->assertEquals('testGid',  TransContext::getGid());
        $this->assertEquals(TransType::XA,  TransContext::getTransType());
        $this->assertEquals('',  TransContext::getBranchId());
        $this->cleanTransContext();

    }

    public function testMySqlDBSpecialRejectsSqlInjectionInXaId()
    {
        $special = new MySqlDBSpecial();
        $this->assertSame("XA start 'gid_1-01'", $special->getXaSQL('start', 'gid_1-01'));
        $this->assertSame("XA start 'svc:order@2026/01-01'", $special->getXaSQL('start', 'svc:order@2026/01-01'));
        $this->assertSame("XA rollback 'gid_1-01'", $special->getXaSQL('abort', 'gid_1-01'));

        $this->expectException(InvalidArgumentException::class);
        $special->getXaSQL('commit', "gid'; DROP TABLE barrier;--");
    }

    public function testDBSpecialFactorySupportsDbTypeDB()
    {
        $config = \Mockery::mock(ConfigInterface::class);
        $config->shouldReceive('get')->with('dtm.barrier.db.type', DbType::MySQL)->andReturn(DbType::DB);
        $special = new MySqlDBSpecial();
        $container = \Mockery::mock(ContainerInterface::class);
        $container->shouldReceive('get')->with(ConfigInterface::class)->andReturn($config);
        $container->shouldReceive('get')->with(MySqlDBSpecial::class)->andReturn($special);

        $this->assertSame($special, (new DBSpecialFactory())($container));
    }

    public function testHyperfDatabaseConfigFetchModeReturnsInt()
    {
        $config = \Mockery::mock(ConfigInterface::class);
        $config->shouldReceive('get')->with('dtm.database.fetch_mode', \PDO::FETCH_ASSOC)->andReturn(\PDO::FETCH_ASSOC);

        $dbConfig = new HyperfDatabaseConfig($config);
        $this->assertSame(\PDO::FETCH_ASSOC, $dbConfig->getFetchMode());
    }

    public function testXaHandleLocalTransExecutesXaEndBeforeRollbackOnException()
    {
        $executedSql = [];
        $dbTransaction = \Mockery::mock(DBTransactionInterface::class);
        $dbTransaction->shouldReceive('xaExec')->andReturnUsing(function (string $sql) use (&$executedSql) {
            $executedSql[] = $sql;
            return 0;
        });
        $dbTransaction->shouldReceive('xaExecute')->once()->andReturn(1);
        $dbTransaction->shouldReceive('reconnect')->once();

        TransContext::init('gid-xa-1', TransType::XA, '01');
        $dtmImp = new DtmImp(new MySqlDBSpecial(), $dbTransaction);

        try {
            $dtmImp->xaHandleLocalTrans(function () {
                throw new RuntimeException('模拟本地业务失败');
            });
            $this->fail('Expected RuntimeException');
        } catch (RuntimeException $e) {
            $this->assertSame('模拟本地业务失败', $e->getMessage());
        }

        $this->assertSame([
            "XA start 'gid-xa-1-01'",
            "XA end 'gid-xa-1-01'",
            "XA rollback 'gid-xa-1-01'",
        ], $executedSql);
    }

    public function testDtmImpUsesConfiguredBarrierTableName()
    {
        $config = \Mockery::mock(ConfigInterface::class);
        $config->shouldReceive('get')->with('dtm.barrier.db.table', 'barrier')->andReturn('dtm_barrier.custom_barrier');

        $dbTransaction = \Mockery::mock(DBTransactionInterface::class);
        $dbTransaction->shouldReceive('xaExec')->once()->with("XA rollback 'gid-t-01'")->andReturn(0);
        $dbTransaction->shouldReceive('xaExecute')->once()->with(
            'INSERT IGNORE INTO dtm_barrier.custom_barrier (trans_type, gid, branch_id, op, barrier_id, reason) VALUES(?,?,?,?,?,?)',
            [TransType::XA, 'gid-t', '01', Operation::ACTION, '01', Branch::BranchRollback]
        )->andReturn(1);

        TransContext::init('gid-t', TransType::XA, '01');
        $dtmImp = new DtmImp(new MySqlDBSpecial(), $dbTransaction, $config);
        $this->assertTrue($dtmImp->xaHandlePhase2('gid-t', '01', Branch::BranchRollback));
    }

    public function testGlobalTransactionSetsRollbackReasonAndIgnoresAbortFailure()
    {
        $api = \Mockery::mock(ApiInterface::class);
        $barrier = \Mockery::mock(Barrier::class);
        $branchIdGenerator = \Mockery::mock(BranchIdGeneratorInterface::class);
        $dtmImp = \Mockery::mock(DtmImp::class);
        $dbTransaction = \Mockery::mock(DBTransactionInterface::class);

        $api->shouldReceive('prepare')->once()->andReturnTrue();
        $api->shouldReceive('abort')->once()->andReturnUsing(function (array $body) {
            $this->assertSame('XA 业务失败', $body['rollback_reason'] ?? null);
            throw new RuntimeException('abort 网络超时');
        });
        $api->shouldNotReceive('submit');

        $xa = new XA($api, $barrier, $branchIdGenerator, $dtmImp, $dbTransaction);
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('XA 业务失败');
        $xa->globalTransaction('gid-xa-abort', function () {
            throw new \LogicException('XA 业务失败');
        });
    }

    protected function cleanTransContext()
    {
        // Clean TransContext
        TransContext::setOp('');
        TransContext::set(static::class . '.localTransaction', null);
        TransContext::set(static::class . '.xaHandlePhase2', null);
        TransContext::set(static::class . '.testCallBranchUseHttp', null);
        TransContext::set(static::class . '.globalTransaction', null);
        TransContext::setGid('');
        TransContext::setTransType('');
        TransContext::setBranchId('');
    }

}