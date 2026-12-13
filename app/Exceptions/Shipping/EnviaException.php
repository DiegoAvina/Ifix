<?php

namespace App\Exceptions\Shipping;

use RuntimeException;

/**
 * Error al hablar con Envia.com. El mensaje es apto para mostrarse al
 * personal en el panel (en español, sin token ni datos de cliente).
 *
 * $ambiguous = true significa que NO se sabe si la operación se hizo:
 * p. ej. generar una guía que agotó el tiempo puede haberla creado y
 * cobrado. En ese caso nunca se reintenta; se verifica primero.
 */
class EnviaException extends RuntimeException
{
    public const NOT_CONFIGURED = 'not_configured';

    public const LABELS_DISABLED = 'labels_disabled';

    public const PRODUCTION_BLOCKED = 'production_blocked';

    public const UNAUTHORIZED = 'unauthorized';

    public const RATE_LIMITED = 'rate_limited';

    public const TIMEOUT = 'timeout';

    public const SERVER = 'server';

    public const INVALID_RESPONSE = 'invalid_response';

    public const API = 'api';

    public function __construct(
        string $message,
        public readonly string $reason,
        public readonly ?int $apiCode = null,
        public readonly ?int $httpStatus = null,
        public readonly bool $ambiguous = false,
    ) {
        parent::__construct($message);
    }

    /**
     * Saldo insuficiente en Envia (código 1110): no tiene caso reintentar.
     */
    public function isInsufficientBalance(): bool
    {
        return $this->apiCode === 1110;
    }

    /**
     * El servicio cotizado no se puede contratar (código 1172): probar el siguiente.
     */
    public function isQuoteOnlyService(): bool
    {
        return $this->apiCode === 1172;
    }

    /**
     * Falta la sucursal de origen para un servicio "Sucursal a puerta".
     * El 1127 es un "Invalid Option" genérico: solo cuenta si el mensaje lo
     * confirma (sandbox 13/12/2026: "Origin branch code is required for
     * branch to home service").
     */
    public function isMissingOriginBranch(): bool
    {
        return $this->apiCode === 1127
            && (bool) preg_match('/\borigin\b.*\bbranch\b|\bbranch\b.*\borigin\b/i', $this->getMessage());
    }
}
