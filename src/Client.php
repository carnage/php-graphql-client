<?php

namespace GraphQL;

use GraphQL\Auth\AuthInterface;
use GraphQL\Exception\QueryError;
use GraphQL\Exception\MethodNotSupportedException;
use GraphQL\Exception\UnexpectedStatusCode;
use GraphQL\QueryBuilder\QueryBuilderInterface;
use GraphQL\Util\GuzzleAdapter;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Psr7\Request;
use Http\Discovery\Psr17FactoryDiscovery;
use Http\Discovery\Psr18ClientDiscovery;
use InvalidArgumentException;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;

class Client
{
    protected ClientInterface $httpClient;

    /** @var array<string|array<string>> */
    protected array $httpHeaders;

    /** @var array<mixed> */
    protected array $options;

    private RequestFactoryInterface $requestFactory;

    private StreamFactoryInterface $streamFactory;

    /**
     * Client constructor.
     *
     * @param array<string,string|array<string>> $authorizationHeaders
     * @param array<string,mixed> $httpOptions
     */
    public function __construct(
        protected string $endpointUrl,
        array $authorizationHeaders = [],
        array $httpOptions = [],
        ?ClientInterface $httpClient = null,
        protected string $requestMethod = 'POST',
        protected ?AuthInterface $auth = null,
        ?RequestFactoryInterface $requestFactory = null,
        ?StreamFactoryInterface $streamFactory = null,
    ) {
        $this->httpHeaders = array_merge(
            $authorizationHeaders,
            $httpOptions['headers'] ?? [],
            ['Content-Type' => 'application/json']
        );

        $this->options = array_filter(
            $httpOptions,
            fn($k) => $k !== 'headers',
            ARRAY_FILTER_USE_KEY,
        );

        $this->httpClient = $httpClient ?? $this->createHttpClient($httpOptions);
        $this->requestFactory = $requestFactory ?? Psr17FactoryDiscovery::findRequestFactory();
        $this->streamFactory = $streamFactory ?? Psr17FactoryDiscovery::findStreamFactory();

        if ($requestMethod !== 'POST') {
            throw new MethodNotSupportedException($requestMethod);
        }
    }

    /**
     * @param array<string,string> $variables
     * @throws QueryError
     */
    public function runQuery(
        Query|QueryBuilderInterface $query,
        bool $resultsAsArray = false,
        array $variables = []
    ): Results {
        if ($query instanceof QueryBuilderInterface) {
            $query = $query->getQuery();
        }

        return $this->runRawQuery((string) $query, $resultsAsArray, $variables);
    }

    /**
     * @param array<string,string> $variables
     * @throws QueryError
     */
    public function runRawQuery(
        string $queryString,
        bool $resultsAsArray = false,
        array $variables = []
    ): Results {
        $request = $this->requestFactory->createRequest($this->requestMethod, $this->endpointUrl);

        foreach ($this->httpHeaders as $header => $value) {
            $request = $request->withHeader($header, $value);
        }

        // Convert empty variables array to empty json object
        if (empty($variables)) {
            $variables = (object) null;
        }
        // Set query in the request body
        $bodyArray = ['query' => (string) $queryString, 'variables' => $variables];
        $request = $request->withBody($this->streamFactory->createStream((string) json_encode($bodyArray)));

        if (isset($this->auth)) {
            // AuthInterface takes a Guzzle request
            $request = $this->auth->run(
                new Request($request->getMethod(), $request->getUri(), $request->getHeaders(), $request->getBody()),
                $this->options,
            );
        }

        // Send api request and get response
        try {
            $response = $this->httpClient->sendRequest($request);
        } catch (ClientException $exception) {
            $response = $exception->getResponse();

            // If exception thrown by client is "400 Bad Request ", then it can be treated as a successful API request
            // with a syntax error in the query, otherwise the exceptions will be propagated
            if ($response->getStatusCode() !== 400) {
                throw $exception;
            }
        }

        // A PSR-18 client returns an error response, where Guzzle throws by default
        if (
            !$this->httpClient instanceof GuzzleAdapter
            && $response->getStatusCode() > 400
            && !isset(json_decode((string) $response->getBody(), true)['errors'])
        ) {
            throw new UnexpectedStatusCode($response);
        }

        // Parse response to extract results
        return new Results($response, $resultsAsArray);
    }

    /** @param array<string,mixed> $httpOptions */
    private function createHttpClient(array $httpOptions): ClientInterface
    {
        if (class_exists(\GuzzleHttp\Client::class)) {
            return new GuzzleAdapter(new \GuzzleHttp\Client($httpOptions));
        }

        if ($this->options !== []) {
            throw new InvalidArgumentException(
                'The "httpOptions" are Guzzle request options: install guzzlehttp/guzzle, or pass a configured client.'
            );
        }

        return Psr18ClientDiscovery::find();
    }
}
