<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 What a Fanatically template import saved, kept with its history row
 (lstr_import_runs.coverage): every destination, by kind, key and scope. A
 template upload isn't tied to one data import, so a page that asks "were this
 listing's templates imported?" reads every template import's coverage and looks
 for the listing (Phase 7, plan design A and G.5).
*/

declare(strict_types=1);

namespace Luster\Import;

use Luster\Repositories\TemplateRevisionRepo;

final class TemplateCoverage
{
    /** The shape toJson() writes. A reader refuses any other. */
    public const FORMAT = 1;

    /** A destination's kind: a listing's own template, a site-wide one (Global or collective), or an email. */
    public const KINDS = ['listing', 'site', 'email'];

    /**
     * @param list<array{type: string, key: string, scope: int, label: string}> $saved
     *        every destination saved
     * @param list<array{type: string, key: string, scope: int, label: string}> $sameAsGlobal
     *        listing destinations picked but not saved, because they came out the same as
     *        the Global Template saved with them and the listing had none of its own: the
     *        listing shows that one
     */
    public function __construct(
        public readonly array $saved,
        public readonly array $sameAsGlobal = [],
    ) {}

    /**
     * From a template import as it was saved: its destinations (ImportController's
     * tplRescueDestinations(), by id) and its record ('saved' and 'skipped', each by
     * destination id, with the label it had then).
     *
     * @param array<string, array<string, mixed>> $destinations
     * @param array<string, mixed>                $imported
     */
    public static function ofImport(array $destinations, array $imported): self
    {
        $entries = static function (array $ids) use ($destinations): array {
            $out = [];
            foreach ($ids as $destId => $record) {
                $dest = $destinations[(string) $destId] ?? null;
                if ($dest === null) {
                    continue;
                }
                $out[] = [
                    'type'  => (string) $dest['type'],
                    'key'   => (string) $dest['key'],
                    'scope' => (int) $dest['scope'],
                    'label' => (string) ($record['label'] ?? ''),
                ];
            }
            return $out;
        };

        return new self($entries((array) ($imported['saved'] ?? [])), $entries((array) ($imported['skipped'] ?? [])));
    }

    public function toJson(): string
    {
        return json_encode(
            ['format' => self::FORMAT, 'saved' => $this->saved, 'same_as_global' => $this->sameAsGlobal],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR,
        );
    }

    /**
     * Reads saved coverage back, refusing anything damaged or of another format
     * (ImportFailure with ImportResult::UNREADABLE). Never unserialize().
     *
     * @throws ImportFailure
     */
    public static function fromJson(string $json): self
    {
        try {
            $data = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw ImportResult::damaged();
        }
        $data = ImportResult::map($data);
        if (($data['format'] ?? null) !== self::FORMAT) {
            throw ImportResult::damaged();
        }

        $read = static function (mixed $list): array {
            $out = [];
            foreach (ImportResult::listOf($list) as $entry) {
                $entry = ImportResult::map($entry);
                $type  = ImportResult::str($entry, 'type');
                if (!in_array($type, self::KINDS, true)) {
                    throw ImportResult::damaged();
                }
                $out[] = [
                    'type'  => $type,
                    'key'   => ImportResult::str($entry, 'key'),
                    'scope' => ImportResult::int($entry, 'scope'),
                    'label' => ImportResult::str($entry, 'label'),
                ];
            }
            return $out;
        };

        return new self($read($data['saved'] ?? null), $read(ImportResult::optional($data, 'same_as_global', [])));
    }

    /**
     * The listings this import reached with a template of their own, or with one
     * that showed the Global Template saved with it: listing id => template keys.
     *
     * @return array<int, list<string>>
     */
    public function listings(): array
    {
        $out = [];
        foreach ([...$this->saved, ...$this->sameAsGlobal] as $entry) {
            if ($entry['type'] === 'listing') {
                $out[$entry['scope']][] = $entry['key'];
            }
        }
        return $out;
    }

    /** Whether it saved anything site-wide: a Global Template, a collective page or an email. */
    public function siteWide(): bool
    {
        foreach ($this->saved as $entry) {
            if ($entry['type'] !== 'listing') {
                return true;
            }
        }
        return false;
    }

    /** Whether it saved any of the Global Templates (the ones every listing without its own uses). */
    public function globalTemplates(): bool
    {
        foreach ($this->saved as $entry) {
            if ($entry['type'] === 'site' && $entry['scope'] === TemplateRevisionRepo::GLOBAL_DEFAULTS_ID) {
                return true;
            }
        }
        return false;
    }
}
