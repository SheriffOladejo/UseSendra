<?php

declare(strict_types=1);

namespace AptosV2\Support;

/**
 * @deprecated Use {@see KoraBankCatalog} with country ZA.
 */
final class KoraZaBankCatalog
{
    /** @return list<array{name: string, slug: string, code: string, aliases: list<string>, country: string, currency: string}> */
    public static function banks(): array
    {
        return KoraBankCatalog::banks('ZA');
    }

    /** @return array{name: string, slug: string, code: string, aliases: list<string>, country: string, currency: string}|null */
    public static function resolve(string $guess): ?array
    {
        return KoraBankCatalog::resolve('ZA', $guess);
    }

    /** @return list<string> */
    public static function exampleBankNames(int $limit = 6): array
    {
        return KoraBankCatalog::exampleBankNames('ZA', $limit);
    }

    public static function examplePrompt(): string
    {
        return KoraBankCatalog::examplePrompt('ZA');
    }
}
