<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 One listing named in a network update post, and what the post says about it.
*/

declare(strict_types=1);

namespace Luster\Support\NetworkUpdates;

/**
 * A subject a post names under one heading.
 *
 * Two keys, both sha256 so they fit any index:
 *  - mentionKey(): this mention within its post (status, name, address and group,
 *    normalised). One post can name the same subject twice for two different
 *    listings (two links, or two group labels); those are two mentions.
 *  - identityKey(): which listing it's about, across posts: the network and the
 *    address when there's a link, else the network, group and name. Timelines and
 *    "safe again" go by it, so one listing's news never hides another's.
 *
 * Two entries a post gives the same mentionKey() ("C++; C#" under one heading) are one
 * mention: the first one's subject, and the others in $spellings, so your own listings
 * at risk can still tell them apart by their exact names.
 */
final class UpdateMention
{
    /** Open for application: it can be adopted. */
    public const AVAILABLE = 'available';

    /** The most other spellings one mention keeps. */
    public const MAX_SPELLINGS = 20;

    /** Overdue, troubled, pending removal or on an extension: it may open soon. */
    public const AT_RISK = 'at_risk';

    /** Taken off the troubles or overdue list: safe again. */
    public const CLEARED = 'cleared';

    /** Finished, updated, moved or upcoming: someone has it. */
    public const TAKEN = 'taken';

    public function __construct(
        public readonly string $status,
        /** The subject as the post writes it (entities decoded, spaces squashed). */
        public readonly string $subject,
        /** The subject's link as written, or ''. */
        public readonly string $link,
        /** The group label above it (TFL's italic sub-category line), or ''. */
        public readonly string $group,
        /** The heading it was under, as written. */
        public readonly string $section,
        /** Y-m-d: a removal or extension date, only ever on an at-risk mention. */
        public readonly ?string $deadline,
        /** @var list<string> Other spellings merged into it, as written, each once by SubjectName::exact(). */
        public readonly array $spellings = [],
    ) {}

    public function subjectNorm(): string
    {
        return SubjectName::name($this->subject);
    }

    public function linkNorm(): string
    {
        return SubjectName::address($this->link);
    }

    public function groupNorm(): string
    {
        return SubjectName::name($this->group);
    }

    public function mentionKey(): string
    {
        return hash('sha256', implode("\n", [$this->status, $this->subjectNorm(), $this->linkNorm(), $this->groupNorm()]));
    }

    public function identityKey(string $network): string
    {
        $link = $this->linkNorm();

        return $link !== ''
            ? hash('sha256', implode("\n", [$network, 'address', $link]))
            : hash('sha256', implode("\n", [$network, 'name', $this->groupNorm(), $this->subjectNorm()]));
    }

    public function withDeadline(?string $deadline): self
    {
        return new self($this->status, $this->subject, $this->link, $this->group, $this->section, $deadline, $this->spellings);
    }

    /** This mention with one more spelling, unless it's this subject's or one it has (by exact()). */
    public function withSpelling(string $subject): self
    {
        $exact = SubjectName::exact($subject);
        if ($exact === SubjectName::exact($this->subject) || count($this->spellings) >= self::MAX_SPELLINGS) {
            return $this;
        }
        foreach ($this->spellings as $spelling) {
            if (SubjectName::exact($spelling) === $exact) {
                return $this;
            }
        }

        return new self($this->status, $this->subject, $this->link, $this->group, $this->section, $this->deadline, [...$this->spellings, $subject]);
    }
}
