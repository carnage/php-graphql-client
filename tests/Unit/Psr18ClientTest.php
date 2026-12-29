<?php

namespace GraphQL\Tests\Unit;

use GraphQL\Auth\AuthInterface;
use GraphQL\Client;
use GraphQL\Exception\QueryError;
use GraphQL\Exception\UnexpectedStatusCode;
use GuzzleHttp\Psr7\Request;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

#[Group('unit')]
#[CoversClass(Client::class)]
#[CoversClass(UnexpectedStatusCode::class)]
class Psr18ClientTest extends TestCase
{
    #[Test]
    public function itBuildsTheRequestWithTheGivenFactories(): void
    {
        $httpClient = self::httpClient(new Response(200, [], '{"data":{"field":"value"}}'));

        $results = self::client($httpClient)->runRawQuery('{ field }', true);

        self::assertSame(['field' => 'value'], $results->getData());
        self::assertInstanceOf(\Nyholm\Psr7\Request::class, $httpClient->request);
        self::assertSame('POST', $httpClient->request->getMethod());
        self::assertSame('http://localhost/query', (string) $httpClient->request->getUri());
        self::assertSame('Basic xyz', $httpClient->request->getHeaderLine('Authorization'));
        self::assertSame('{"query":"{ field }","variables":{}}', (string) $httpClient->request->getBody());
    }

    #[Test]
    #[TestWith([401])]
    #[TestWith([404])]
    #[TestWith([500])]
    public function itRefusesAnErrorStatusWithoutGraphQlErrors(int $status): void
    {
        $response = new Response($status, [], '"refused"');

        try {
            self::client(self::httpClient($response))->runRawQuery('{ field }');
            self::fail('The error status was ignored.');
        } catch (UnexpectedStatusCode $exception) {
            self::assertSame($status, $exception->getCode());
            self::assertSame($response, $exception->getResponse());
        }
    }

    #[Test]
    #[TestWith([400])]
    #[TestWith([422])]
    public function itReportsTheGraphQlErrorsOfAnErrorStatus(int $status): void
    {
        $this->expectException(QueryError::class);
        $this->expectExceptionMessage('unknown field');

        self::client(self::httpClient(new Response($status, [], '{"errors":[{"message":"unknown field"}]}')))
            ->runRawQuery('{ field }');
    }

    #[Test]
    public function itPassesAGuzzleRequestToTheAuth(): void
    {
        $httpClient = self::httpClient(new Response(200, [], '{"data":{}}'));
        $auth = new class implements AuthInterface {
            public function run(Request $request, array $options = []): RequestInterface
            {
                return $request->withHeader('X-Signature', hash('sha256', (string) $request->getBody()));
            }
        };

        (new Client('http://localhost/query', httpClient: $httpClient, auth: $auth))->runRawQuery('{ field }');

        self::assertSame(
            hash('sha256', '{"query":"{ field }","variables":{}}'),
            $httpClient->request->getHeaderLine('X-Signature'),
        );
        self::assertSame('application/json', $httpClient->request->getHeaderLine('Content-Type'));
    }

    private static function client(ClientInterface $httpClient): Client
    {
        $factory = new Psr17Factory();

        return new Client(
            'http://localhost/query',
            ['Authorization' => 'Basic xyz'],
            httpClient: $httpClient,
            requestFactory: $factory,
            streamFactory: $factory,
        );
    }

    private static function httpClient(ResponseInterface $response): ClientInterface
    {
        return new class ($response) implements ClientInterface {
            public ?RequestInterface $request = null;

            public function __construct(private readonly ResponseInterface $response)
            {
            }

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $this->request = $request;

                return $this->response;
            }
        };
    }
}
