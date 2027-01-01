<?php

declare(strict_types=1);
/**
 * This file is part of DTM-PHP.
 *
 * @license  https://github.com/dtm-php/dtm-client/blob/master/LICENSE
 */
namespace DtmClientTest\Cases;

use DtmClient\Barrier;
use DtmClient\ConfigProvider;
use DtmClient\Constants\Branch;
use DtmClient\Constants\DbType;
use DtmClient\Constants\Operation;
use DtmClient\Constants\Protocol;
use DtmClient\Constants\TransType;
use DtmClient\DbBarrier;
use DtmClient\DbTransaction\DBTransactionInterface;
use DtmClient\DtmImp;
use DtmClient\Middleware\DtmMiddleware;
use DtmClient\MySqlBarrier;
use DtmClient\TransContext;
use Hyperf\Config\Config;
use Hyperf\Contract\ConfigInterface;
use Hyperf\Contract\StdoutLoggerInterface;
use Hyperf\Di\Container;
use Hyperf\Di\Definition\DefinitionSource;
use Mockery;
use Psr\Http\Message\ResponseInterface;

class ContainerResolutionTest extends AbstractTestCase
{
    public function testHyperfContainerInjectsCustomBarrierTableIntoBarriersAndDtmImp()
    {
        $config = new Config([
            'dtm' => [
                'protocol' => Protocol::HTTP,
                'barrier' => [
                    'db' => [
                        'type' => DbType::MySQL,
                        'table' => 'dtm_barrier.custom_tbl',
                    ],
                ],
            ],
        ]);

        $dbTransaction = Mockery::mock(DBTransactionInterface::class);
        $dbTransaction->shouldReceive('execute')->once()->with(
            'INSERT IGNORE INTO dtm_barrier.custom_tbl (trans_type, gid, branch_id, op, barrier_id, reason) values(?,?,?,?,?,?)',
            [TransType::MSG, 'gid-di-1', Branch::MsgDoBranch0, Branch::MsgDoOp, Branch::MsgDoBarrier1, Operation::ROLLBACK]
        )->andReturn(0);
        $dbTransaction->shouldReceive('query')->once()->with(
            'select reason from dtm_barrier.custom_tbl where gid=? and branch_id=? and op=? and barrier_id=? limit 1',
            ['gid-di-1', Branch::MsgDoBranch0, Branch::MsgDoOp, Branch::MsgDoBarrier1]
        )->andReturn([['reason' => TransType::MSG]]);

        $dbTransaction->shouldReceive('xaExec')->once()->with("XA rollback 'gid-di-xa-01'")->andReturn(0);
        $dbTransaction->shouldReceive('xaExecute')->once()->with(
            'INSERT IGNORE INTO dtm_barrier.custom_tbl (trans_type, gid, branch_id, op, barrier_id, reason) VALUES(?,?,?,?,?,?)',
            [TransType::XA, 'gid-di-xa', '01', Operation::ACTION, '01', Branch::BranchRollback]
        )->andReturn(1);

        $logger = Mockery::mock(StdoutLoggerInterface::class);

        $dependencies = (new ConfigProvider())()['dependencies'];
        $dependencies[ConfigInterface::class] = fn () => $config;
        $dependencies[DBTransactionInterface::class] = fn () => $dbTransaction;
        $dependencies[StdoutLoggerInterface::class] = fn () => $logger;

        $container = new Container(new DefinitionSource($dependencies));

        // 验证容器自动装配的 Barrier -> MySqlBarrier / DbBarrier 确实注入了 ConfigInterface
        $barrier = $container->get(Barrier::class);
        $this->assertTrue($barrier->queryPrepared(TransType::MSG, 'gid-di-1'));
        $this->assertInstanceOf(MySqlBarrier::class, $container->get(MySqlBarrier::class));
        $this->assertInstanceOf(DbBarrier::class, $container->get(DbBarrier::class));

        // 验证容器自动装配的 DtmImp 确实读取了 dtm.barrier.db.table
        TransContext::init('gid-di-xa', TransType::XA, '01');
        $dtmImp = $container->get(DtmImp::class);
        $this->assertTrue($dtmImp->xaHandlePhase2('gid-di-xa', '01', Branch::BranchRollback));

        // 验证不绑定全局 Psr\Http\Message\ResponseInterface 也能正常解析 DtmMiddleware
        $middleware = $container->get(DtmMiddleware::class);
        $this->assertInstanceOf(DtmMiddleware::class, $middleware);

        // 同时验证手动传入任意 PSR-7 ResponseInterface 实现（向后兼容）
        $customResponse = Mockery::mock(ResponseInterface::class);
        $customMiddleware = new DtmMiddleware($barrier, $customResponse, $config, $logger);
        $this->assertInstanceOf(DtmMiddleware::class, $customMiddleware);
    }
}
