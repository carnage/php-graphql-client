<?php

namespace GraphQL\Exception;

use Psr\Http\Message\ResponseInterface;
use RuntimeException;

class UnexpectedStatusCode extends RuntimeException
{
    public function __construct(private ResponseInterface $response)
    {
        parent::__construct(
            sprintf('Unexpected HTTP status %d %s', $response->getStatusCode(), $response->getReasonPhrase()),
            $response->getStatusCode(),
        );
    }

    public function getResponse(): ResponseInterface
    {
        return $this->response;
    }
}
