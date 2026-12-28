<?php

declare(strict_types=1);

namespace App\Core\Diagnostics\Replication;

/**
 * Un jeu de GTID de MySQL (`uuid:1-5:7-9,uuid2:1-3`), tel que le serveur le rend dans `gtid_executed` : des intervalles de numéros
 * par identifiant de serveur. Pur : les opérations (différence, comptage) se font ici, jamais par une requête envoyée à une cible
 * avec un texte reçu. Un texte qui n'a pas cette forme est refusé.
 */
final readonly class MySqlGtidSet
{
    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';
    private const INTERVAL = '/^([0-9]{1,18})(?:-([0-9]{1,18}))?$/D';

    /**
     * @param array<string, list<array{int, int}>> $intervals identifiant de serveur => intervalles triés, sans recouvrement
     */
    private function __construct(private array $intervals)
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
        $raw = [];
        foreach (explode(',', $text) as $entry) {
            $parts = explode(':', strtolower($entry));
            $uuid = array_shift($parts);
            if (1 !== preg_match(self::UUID, $uuid) || [] === $parts) {
                throw new \InvalidArgumentException('Not a GTID set.');
            }
            foreach ($parts as $part) {
                if (1 !== preg_match(self::INTERVAL, $part, $m)) {
                    throw new \InvalidArgumentException('Not a GTID set.');
                }
                $from = (int) $m[1];
                $to = (int) ($m[2] ?? $m[1]);
                if ($from < 1 || $to < $from) {
                    throw new \InvalidArgumentException('Not a GTID set.');
                }
                $raw[$uuid][] = [$from, $to];
            }
        }

        return new self(array_map(self::merge(...), $raw));
    }

    public function isEmpty(): bool
    {
        return [] === $this->intervals;
    }

    public function transactionCount(): int
    {
        $count = 0;
        foreach ($this->intervals as $list) {
            foreach ($list as [$from, $to]) {
                $count += $to - $from + 1;
            }
        }

        return $count;
    }

    /**
     * Ce que ce jeu contient et que l'autre n'a pas.
     */
    public function subtract(self $other): self
    {
        $result = [];
        foreach ($this->intervals as $uuid => $list) {
            $left = $list;
            foreach ($other->intervals[$uuid] ?? [] as [$cutFrom, $cutTo]) {
                $next = [];
                foreach ($left as [$from, $to]) {
                    if ($cutTo < $from || $cutFrom > $to) {
                        $next[] = [$from, $to];

                        continue;
                    }
                    if ($from < $cutFrom) {
                        $next[] = [$from, $cutFrom - 1];
                    }
                    if ($to > $cutTo) {
                        $next[] = [$cutTo + 1, $to];
                    }
                }
                $left = $next;
            }
            if ([] !== $left) {
                $result[$uuid] = $left;
            }
        }

        return new self($result);
    }

    public function toString(): string
    {
        $entries = [];
        foreach ($this->intervals as $uuid => $list) {
            $entries[] = $uuid.implode('', array_map(static fn (array $i): string => ':'.($i[0] === $i[1] ? (string) $i[0] : $i[0].'-'.$i[1]), $list));
        }

        return implode(',', $entries);
    }

    /**
     * @param list<array{int, int}> $list
     *
     * @return list<array{int, int}>
     */
    private static function merge(array $list): array
    {
        usort($list, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $merged = [];
        foreach ($list as [$from, $to]) {
            $last = \count($merged) - 1;
            if ($last >= 0 && $from <= $merged[$last][1] + 1) {
                $merged[$last] = [$merged[$last][0], max($merged[$last][1], $to)];

                continue;
            }
            $merged[] = [$from, $to];
        }

        return $merged;
    }
}
