<?php
namespace OZPB;
defined('ABSPATH') || exit;

final class AccountContext {
    public function __construct(
        public readonly string $id,
        public readonly int $version,
        public readonly string $mode,
        public readonly string $merchantId,
        public readonly string $clientId,
        public readonly string $clientSecret,
        public readonly string $webhookId,
        public readonly string $type = 'api',
        public readonly string $email = '',
        public readonly string $pdtToken = ''
    ) {}
}
