<?php

declare(strict_types=1);

namespace Agenciafmd\Tiktok\Exceptions;

use RuntimeException;
use Throwable;

/**
 * Erro devolvido pela API do TikTok ou ocorrido ao chamá-la.
 *
 * A mensagem nunca leva tokens nem o `client_secret`.
 */
final class TiktokApiException extends RuntimeException
{
    /**
     * Códigos que indicam que o cliente precisa autorizar o app de novo.
     *
     * @var list<string>
     */
    private const array TOKEN_ERRORS = [
        'access_token_invalid',
        'scope_not_authorized',
        'scope_permission_missed',
        'invalid_grant',
        'reconnection_required',
    ];

    public function __construct(
        public readonly string $errorCode,
        string $message = '',
        public readonly ?string $logId = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message !== '' ? $message : $errorCode, previous: $previous);
    }

    public function isTokenError(): bool
    {
        return in_array($this->errorCode, self::TOKEN_ERRORS, true);
    }
}
