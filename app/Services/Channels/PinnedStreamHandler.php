<?php

namespace App\Services\Channels;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

/**
 * Sends Guzzle requests to addresses that were already checked, for servers without the PHP cURL
 * extension. Guzzle's own handler looks the host up again there, so the answer could have changed.
 * The host name is still used for the Host header and the certificate. Redirects are not followed.
 */
class PinnedStreamHandler
{
    private const DEFAULT_TIMEOUT = 10;

    /**
     * @param string[] $ips
     */
    public function __construct(private array $ips)
    {
    }

    public function __invoke(RequestInterface $request, array $options): PromiseInterface
    {
        $uri = $request->getUri();
        $host = $uri->getHost();
        $deadline = microtime(true) + (float)(($options['timeout'] ?? 0) ?: self::DEFAULT_TIMEOUT);

        $headers = ['Connection: close'];
        foreach ($request->withoutHeader('Connection')->getHeaders() as $name => $values) {
            foreach ($values as $value) {
                $headers[] = $name . ': ' . $value;
            }
        }

        $error = 'no address to connect to';
        foreach ($this->ips as $ip) {
            $left = $deadline - microtime(true);
            if ($left <= 0) {
                break;
            }

            $context = stream_context_create([
                'http' => [
                    'method' => $request->getMethod(),
                    'header' => $headers,
                    'content' => (string)$request->getBody(),
                    'protocol_version' => '1.1',
                    'timeout' => $left,
                    'follow_location' => 0,
                    'ignore_errors' => true,
                ],
                'ssl' => [
                    'peer_name' => trim($host, '[]'),
                    'verify_peer' => true,
                    'verify_peer_name' => true,
                ],
            ]);

            $target = $uri->withHost(str_contains($ip, ':') ? "[$ip]" : $ip)->withUserInfo('')->withFragment('');
            // The first warning names the cause (certificate, refused), the last one only says it failed
            $warning = null;
            set_error_handler(static function (int $severity, string $message) use (&$warning): bool {
                $warning ??= $message;
                return true;
            });
            try {
                $stream = fopen((string)$target, 'rb', false, $context);
                $body = $stream ? stream_get_contents($stream) : false;
                $lines = $stream ? (stream_get_meta_data($stream)['wrapper_data'] ?? []) : [];
                if ($stream) {
                    fclose($stream);
                }
            } finally {
                restore_error_handler();
            }

            $response = $body === false ? null : self::response($lines, $body);
            if ($response !== null) {
                return Create::promiseFor($response);
            }
            $error = $warning ?? 'no answer';
        }

        return Create::rejectionFor(new ConnectException("Could not connect to {$host}: {$error}", $request));
    }

    private static function response(array $lines, string $body): ?Response
    {
        $status = null;
        $headers = [];
        foreach ($lines as $line) {
            if (preg_match('~^HTTP/\S+\s+(\d{3})~', $line, $match)) {
                // A "100 Continue" can come before the real answer
                $status = (int)$match[1];
                $headers = [];
            } elseif (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                // PHP has already put a chunked body together
                if (strcasecmp(trim($name), 'Transfer-Encoding') !== 0) {
                    $headers[trim($name)][] = trim($value);
                }
            }
        }
        return $status === null ? null : new Response($status, $headers, $body);
    }
}
