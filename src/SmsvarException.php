<?php

declare(strict_types=1);

namespace Smsvar;

/**
 * Thrown for every failed request. Branch on getErrorCode() (for example "price_changed",
 * "no_numbers", "insufficient_balance"); the message is translated. Errors raised by the SDK
 * itself use "timeout", "order_cancelled", "network_error" and "invalid_response".
 */
class SmsvarException extends \RuntimeException
{
    /** @var string */
    private $errorCode;
    /** @var int|null */
    private $httpStatus;
    /** @var array<string, mixed> */
    private $response;

    /**
     * @param array<string, mixed> $response
     */
    public function __construct(string $errorCode, string $message, ?int $httpStatus = null, array $response = array())
    {
        parent::__construct($message);
        $this->errorCode = $errorCode;
        $this->httpStatus = $httpStatus;
        $this->response = $response;
    }

    public function getErrorCode(): string
    {
        return $this->errorCode;
    }

    public function getHttpStatus(): ?int
    {
        return $this->httpStatus;
    }

    /** @return array<string, mixed> Raw JSON body of the error response. */
    public function getResponse(): array
    {
        return $this->response;
    }

    /** Current price for "price_changed"; buy again with it as max price to accept it. */
    public function getNewPrice(): ?float
    {
        return $this->number('new_price', 'yeni_fiyat');
    }

    /** Seconds until the order can be cancelled, for "cancel_too_early". */
    public function getRetryAfter(): ?int
    {
        $v = $this->number('retry_after');
        return $v === null ? null : (int) $v;
    }

    /** Price of the number, for "insufficient_balance". */
    public function getPrice(): ?float
    {
        return $this->number('price');
    }

    /** Balance at the time of the request, for "insufficient_balance". */
    public function getBalance(): ?float
    {
        return $this->number('balance');
    }

    private function number(string ...$keys): ?float
    {
        foreach ($keys as $key) {
            if (isset($this->response[$key]) && is_numeric($this->response[$key])) {
                return (float) $this->response[$key];
            }
        }
        return null;
    }
}
