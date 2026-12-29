<?php

declare(strict_types=1);

namespace App\Core\Diagnostics\Replication;

/**
 * Une position GTID de MariaDB (`0-1-100,1-2-50` : domaine, serveur, numéro), une entrée par domaine. MariaDB ne garde qu'un numéro
 * par domaine : « en avance » veut dire un numéro plus grand dans le même domaine, et le nombre de transactions qui en découle est
 * une estimation (deux serveurs d'un même domaine qui ont écrit chacun de leur côté ne se distinguent pas par ce seul numéro).
 */
final readonly class MariaDbGtidPosition
{
    private const ENTRY = '/^([0-9]{1,10})-([0-9]{1,10})-([0-9]{1,18})$/D';

    /**
     * @param array<int, array{int, int, int}> $entries domaine => [serveur, numéro, transactions comptées]
     */
    private function __construct(private array $entries)
    {
    }

    /**
     * @throws \InvalidArgumentException
     */
    public static function parse(string $text): self
    {
        $text = preg_replace('/\s+/', '', $text) ?? '';
        if ('' === $text) {
            return new self([]);
        }
        $entries = [];
        foreach (explode(',', $text) as $entry) {
            if (1 !== preg_match(self::ENTRY, $entry, $m) || isset($entries[(int) $m[1]])) {
                throw new \InvalidArgumentException('Not a MariaDB GTID position.');
            }
            $entries[(int) $m[1]] = [(int) $m[2], (int) $m[3], (int) $m[3]];
        }
        ksort($entries);

        return new self($entries);
    }

    public function isEmpty(): bool
    {
        return [] === $this->entries;
    }

    public function transactionCount(): int
    {
        return array_sum(array_map(static fn (array $e): int => $e[2], $this->entries));
    }

    /**
     * Les domaines où cette position est plus avancée que l'autre (un domaine absent de l'autre vaut 0).
     */
    public function aheadOf(self $other): self
    {
        $ahead = [];
        foreach ($this->entries as $domain => [$server, $sequence]) {
            $theirs = ($other->entries[$domain] ?? [0, 0, 0])[1];
            if ($sequence > $theirs) {
                $ahead[$domain] = [$server, $sequence, $sequence - $theirs];
            }
        }

        return new self($ahead);
    }

    public function toString(): string
    {
        return implode(',', array_map(static fn (int $domain, array $e): string => $domain.'-'.$e[0].'-'.$e[1], array_keys($this->entries), $this->entries));
    }
}
