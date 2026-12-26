<?php

namespace ESolution\BNIPayment\Exceptions;

use Illuminate\Http\Client\ConnectionException;

/** Every outbound failure: HTTP error, BNI error code, or no connection (bniCode CONNECTION_ERROR). */
class BniApiException extends BniException
{
    public const CONNECTION_ERROR = 'CONNECTION_ERROR';

    public function __construct(
        string $message,
        public readonly string $bniCode = '',
        public readonly array $response = [],
        public readonly array $context = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    /** The request may or may not have reached BNI (timeout): check the status before resending. */
    public static function connection(ConnectionException $e, array $context = []): self
    {
        return new self('Connection to BNI failed: '.$e->getMessage(), self::CONNECTION_ERROR, [], $context, $e);
    }

    public function context(): array
    {
        return [
            'bni_code' => $this->bniCode,
            'response' => $this->response,
            'context' => $this->context,
        ];
    }
}
