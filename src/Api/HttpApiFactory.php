<?php

declare(strict_types=1);
/**
 * This file is part of DTM-PHP.
 *
 * @license  https://github.com/dtm-php/dtm-client/blob/master/LICENSE
 */
namespace DtmClient\Api;

use GuzzleHttp\Client;
use Hyperf\Contract\ConfigInterface;
use Hyperf\Guzzle\HandlerStackFactory;
use Psr\Container\ContainerInterface;

class HttpApiFactory
{
    public function __invoke(ContainerInterface $container)
    {
        $config = $container->get(ConfigInterface::class);
        $server = (string) $config->get('dtm.server', '127.0.0.1');
        $port = $config->get('dtm.port.http', 36789);
        $options = $config->get('dtm.guzzle.options', []);

        $baseUri = HttpApi::buildBaseUri($server, $port);
        $defaultOptions = [
            'base_uri' => $baseUri,
            'http_errors' => false,
        ];

        // 禁用 HandlerStackFactory 默认的 RetryMiddleware，避免 HTTP 层隐式重发非幂等分支请求
        if (! isset($options['handler']) && class_exists(HandlerStackFactory::class) && (extension_loaded('swoole') || extension_loaded('swow'))) {
            $defaultOptions['handler'] = (new HandlerStackFactory())->create([], ['retry' => null]);
        }

        $client = new Client(array_merge($defaultOptions, $options));
        return new HttpApi($client, $config);
    }
}
