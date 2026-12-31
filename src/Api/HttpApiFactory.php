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

        $baseUri = $this->buildBaseUri($server, $port);
        $defaultOptions = [
            'base_uri' => $baseUri,
            'http_errors' => false,
            'timeout' => 10,
        ];

        if (! isset($options['handler']) && class_exists(HandlerStackFactory::class) && (extension_loaded('swoole') || extension_loaded('swow'))) {
            $defaultOptions['handler'] = (new HandlerStackFactory())->create();
        }

        $client = new Client(array_merge($defaultOptions, $options));
        return new HttpApi($client, $config);
    }

    protected function buildBaseUri(string $server, mixed $port): string
    {
        $server = rtrim($server, '/');
        if (! str_starts_with($server, 'http://') && ! str_starts_with($server, 'https://')) {
            $server = 'http://' . $server;
        }
        if (empty($port)) {
            return $server;
        }
        $parsed = parse_url($server);
        if (isset($parsed['port'])) {
            return $server;
        }
        return $server . ':' . $port;
    }
}
