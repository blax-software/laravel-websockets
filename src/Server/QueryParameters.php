<?php

namespace BlaxSoftware\LaravelWebSockets\Server;

use Psr\Http\Message\RequestInterface;

class QueryParameters
{
    /**
     * The Request object.
     *
     * @var \Psr\Http\Message\RequestInterface
     */
    protected $request;

    public static function create(RequestInterface $request)
    {
        return new static($request);
    }

    /**
     * Initialize the class.
     *
     * @param  \Psr\Http\Message\RequestInterface  $request
     * @return void
     */
    public function __construct(RequestInterface $request)
    {
        $this->request = $request;
    }

    /**
     * Get all query parameters.
     *
     * @return array
     */
    public function all(): array
    {
        $queryParameters = [];

        parse_str($this->request->getUri()->getQuery(), $queryParameters);

        return $queryParameters;
    }

    /**
     * Get a specific query parameter. A missing parameter, or one sent as an
     * array (`?appKey[]=x`), reads as an empty string.
     *
     * @param  string  $name
     * @return string
     */
    public function get(string $name): string
    {
        $value = $this->all()[$name] ?? '';

        return is_string($value) ? $value : '';
    }
}
