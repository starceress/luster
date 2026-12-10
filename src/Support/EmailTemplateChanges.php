<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Changes one email template and keeps what it replaced, so it can be undone. The
 change and its undo record land together or not at all.
*/

declare(strict_types=1);

namespace Luster\Support;

use Luster\Core\Database;
use Luster\Support\TemplateCheck\TemplateCheckRevision;

/**
 * For the changes Luster offers to make to an owner's emails. Saving from the Emails
 * page doesn't come through here: that's the owner typing, and it has no undo.
 *
 * Unlike EmailTemplateRepo::save(), nothing here swallows an error. A change that
 * didn't happen must never be reported as done.
 *
 * Every change says what it expects to find, as a fingerprint() of the template, and
 * refuses if that isn't what's there. So a preview can't apply over an edit made since
 * it was shown, and an undo can't wipe out one. Each template keeps one undo, its latest.
 */
final class EmailTemplateChanges
{
    public const DONE    = 'done';
    public const CHANGED = 'changed';
    public const GONE    = 'gone';

    public function __construct(private readonly Database $db) {}

    /**
     * What a template says right now, or a fixed value when it has no row. The Emails
     * page sends line endings as \r\n and trims, so an unchanged Save still matches.
     */
    public static function fingerprint(?object $row): string
    {
        if ($row === null) {
            return hash('sha256', 'no row');
        }

        return hash('sha256', implode("\0", [
            $row->enabled ? '1' : '0',
            trim($row->subject),
            str_replace(["\r\n", "\r"], "\n", trim($row->body)),
        ]));
    }

    /**
     * One template as it's stored. Raises an error rather than saying it isn't there.
     *
     * @return object{enabled: bool, subject: string, body: string}|null
     */
    public function read(int $listingId, string $type): ?object
    {
        return $this->fetch($listingId, $type, '');
    }

    /** Puts new words in a template, leaving it on or off as it was. */
    public function replace(int $listingId, string $type, string $expected, string $subject, string $body): string
    {
        return $this->change($listingId, $type, $expected, (object) ['subject' => $subject, 'body' => $body]);
    }

    /** Deletes a template's row. */
    public function remove(int $listingId, string $type, string $expected): string
    {
        return $this->change($listingId, $type, $expected, null);
    }

    /**
     * Puts a new body in a template, inside a transaction the caller already has open
     * and will commit or roll back itself. That's for a change that's one part of a
     * bigger save, like the Fanatically template import: nothing here commits, and
     * CHANGED leaves it to the caller to roll everything back.
     *
     * The subject stays as it is. A row with a blank subject is passed over when an
     * email is sent, so it gets $subjectIfBlank (the built-in subject), or the new
     * body would never be used. A new row gets it too.
     *
     * @return self::DONE|self::CHANGED
     */
    public function replaceBodyWithin(int $listingId, string $type, string $expected, string $body, string $subjectIfBlank): string
    {
        if (!$this->db->pdo()->inTransaction()) {
            throw new \LogicException('replaceBodyWithin() runs inside the caller\'s transaction, and none is open.');
        }

        $current = $this->fetch($listingId, $type, $this->db->forUpdate());
        if (self::fingerprint($current) !== $expected) {
            return self::CHANGED;
        }
        $subject = $current !== null && trim($current->subject) !== '' ? $current->subject : $subjectIfBlank;

        return $this->store($listingId, $type, $current, (object) ['subject' => $subject, 'body' => $body]);
    }

    /**
     * @param object{subject: string, body: string}|null $new Null deletes the row.
     * @return self::DONE|self::CHANGED
     */
    private function change(int $listingId, string $type, string $expected, ?object $new): string
    {
        return $this->inTransaction(function () use ($listingId, $type, $expected, $new): string {
            $current = $this->fetch($listingId, $type, $this->db->forUpdate());
            if (self::fingerprint($current) !== $expected) {
                return self::CHANGED;
            }

            return $this->store($listingId, $type, $current, $new);
        });
    }

    /**
     * Writes the change and keeps what it replaced as the template's one undo. The
     * caller has read $current with a lock and checked it's what it expected.
     *
     * @param object{enabled: bool, subject: string, body: string}|null $current
     * @param object{subject: string, body: string}|null $new Null deletes the row.
     * @return self::DONE
     */
    private function store(int $listingId, string $type, ?object $current, ?object $new): string
    {
        $after = $new === null ? null : (object) [
            'enabled' => $current === null ? true : $current->enabled,
            'subject' => $new->subject,
            'body'    => $new->body,
        ];

        $this->db->prepare('DELETE FROM lstr_email_template_revisions WHERE fanlisting_id = :fid AND type = :type')
            ->execute(['fid' => $listingId, 'type' => $type]);
        $this->db->prepare(
            'INSERT INTO lstr_email_template_revisions (fanlisting_id, type, had_row, enabled, subject, body, left_fingerprint)
             VALUES (:fid, :type, :had_row, :enabled, :subject, :body, :left_fingerprint)'
        )->execute([
            'fid'              => $listingId,
            'type'             => $type,
            'had_row'          => $current === null ? 0 : 1,
            'enabled'          => $current === null || $current->enabled ? 1 : 0,
            'subject'          => $current->subject ?? '',
            'body'             => $current->body ?? '',
            'left_fingerprint' => self::fingerprint($after),
        ]);

        $this->write($listingId, $type, $current !== null, $after);

        return self::DONE;
    }

    /** @return self::DONE|self::CHANGED|self::GONE */
    public function undo(int $revisionId): string
    {
        return $this->inTransaction(function () use ($revisionId): string {
            $stmt = $this->db->prepare('SELECT * FROM lstr_email_template_revisions WHERE id = :id' . $this->db->forUpdate());
            $stmt->execute(['id' => $revisionId]);
            $revision = $stmt->fetch();
            if ($revision === false) {
                return self::GONE;
            }

            $listingId = (int) $revision['fanlisting_id'];
            $type      = (string) $revision['type'];
            $current   = $this->fetch($listingId, $type, $this->db->forUpdate());
            if (self::fingerprint($current) !== $revision['left_fingerprint']) {
                return self::CHANGED;
            }

            $this->write($listingId, $type, $current !== null, (int) $revision['had_row'] === 1 ? (object) [
                'enabled' => (int) $revision['enabled'] === 1,
                'subject' => (string) $revision['subject'],
                'body'    => (string) $revision['body'],
            ] : null);

            $this->db->prepare('DELETE FROM lstr_email_template_revisions WHERE id = :id')->execute(['id' => $revisionId]);

            return self::DONE;
        });
    }

    /**
     * The changes that can still be undone, newest first. One that's been edited over
     * since has nothing left to undo, so it isn't listed. It's only for showing on the
     * page, so before the migration has run this is just an empty list.
     *
     * @return list<array{id: int, listing_id: int, type: string, created_at: string}>
     */
    public function undoable(): array
    {
        try {
            $rows = $this->db->prepare('SELECT id, fanlisting_id, type, left_fingerprint, created_at FROM lstr_email_template_revisions ORDER BY id DESC');
            $rows->execute();

            $undoable = [];
            foreach ($rows->fetchAll() as $row) {
                if (self::fingerprint($this->read((int) $row['fanlisting_id'], (string) $row['type'])) === $row['left_fingerprint']) {
                    $undoable[] = [
                        'id'         => (int) $row['id'],
                        'listing_id' => (int) $row['fanlisting_id'],
                        'type'       => (string) $row['type'],
                        'created_at' => (string) $row['created_at'],
                    ];
                }
            }

            return $undoable;
        } catch (\Throwable $e) {
            error_log('[Luster] Reading email template undo history failed: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * @param callable(): string $work
     */
    private function inTransaction(callable $work): string
    {
        $this->db->beginTransaction();
        try {
            $outcome = $work();
            if ($outcome === self::DONE) {
                $this->db->commit();
            } else {
                $this->db->rollBack();
            }

            return $outcome;
        } catch (\Throwable $e) {
            if ($this->db->pdo()->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /** @return object{enabled: bool, subject: string, body: string}|null */
    private function fetch(int $listingId, string $type, string $lock): ?object
    {
        $stmt = $this->db->prepare(
            'SELECT enabled, subject, body FROM lstr_email_templates WHERE fanlisting_id = :fid AND type = :type' . $lock
        );
        $stmt->execute(['fid' => $listingId, 'type' => $type]);
        $row = $stmt->fetch();

        return $row === false ? null : (object) [
            'enabled' => (bool) $row['enabled'],
            'subject' => (string) $row['subject'],
            'body'    => (string) $row['body'],
        ];
    }

    /** @param object{enabled: bool, subject: string, body: string}|null $row Null deletes it. */
    private function write(int $listingId, string $type, bool $exists, ?object $row): void
    {
        TemplateCheckRevision::withBump($this->db, function () use ($listingId, $type, $exists, $row): void {
            if ($row === null) {
                $this->db->prepare('DELETE FROM lstr_email_templates WHERE fanlisting_id = :fid AND type = :type')
                    ->execute(['fid' => $listingId, 'type' => $type]);
                return;
            }

            $sql = $exists
                ? 'UPDATE lstr_email_templates SET enabled = :enabled, subject = :subject, body = :body WHERE fanlisting_id = :fid AND type = :type'
                : 'INSERT INTO lstr_email_templates (fanlisting_id, type, enabled, subject, body) VALUES (:fid, :type, :enabled, :subject, :body)';

            $this->db->prepare($sql)->execute([
                'fid'     => $listingId,
                'type'    => $type,
                'enabled' => $row->enabled ? 1 : 0,
                'subject' => $row->subject,
                'body'    => $row->body,
            ]);
        });
    }
}
