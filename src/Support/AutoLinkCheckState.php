<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Where the automatic link check has got to, as the one line of text saved in
 the auto_link_check_run site setting. Support\AutoLinkCheck reads it, works
 out the next one with the methods here, and saves it with a claim.
*/

declare(strict_types=1);

namespace Luster\Support;

/**
 * The automatic link check's state, saved as twelve words in one setting:
 *
 *   <state> <save count> <held until> <stage> <last id>
 *   <target stage> <target id> <in flight> <cuts>
 *   <affiliates done> <joined done> <started>
 *
 * state           running or idle
 * save count      one more on every save, so a saved value never repeats and a
 *                 claim ("change it only if it still says what I read") can't
 *                 be fooled by an old value coming back
 * held until      Unix time the current call's hold runs out; 0 means free now
 * stage           affiliates or joined: which list the run is going through
 * last id         the last record of that list that was checked (or skipped)
 * target stage/id the record the cut count belongs to ('-' and 0 when none)
 * in flight       1 only while a call is checking the target record
 * cuts            how many calls were cut off while checking the target
 * ... done        records checked so far in this run
 * started         Unix time the run started
 *
 * Every method that gives a new state adds one to the save count, because each
 * new state is about to be saved. The object never changes: each method returns
 * a new one.
 */
final class AutoLinkCheckState
{
    public const RUNNING = 'running';
    public const IDLE    = 'idle';

    public const AFFILIATES = 'affiliates';
    public const JOINED     = 'joined';

    private const NO_TARGET = '-';

    private function __construct(
        public readonly string $state,
        public readonly int $saves,
        public readonly int $heldUntil,
        public readonly string $stage,
        public readonly int $lastId,
        public readonly string $targetStage,
        public readonly int $targetId,
        public readonly bool $inFlight,
        public readonly int $cuts,
        public readonly int $affiliatesDone,
        public readonly int $joinedDone,
        public readonly int $started,
    ) {}

    /**
     * The saved line, or an idle state with nothing done when there's none or it
     * can't be read. A claim always compares against the text that was really
     * read, so reading a damaged line as idle can't make two calls both win.
     */
    public static function parse(?string $saved): self
    {
        $words = $saved === null ? [] : explode(' ', trim($saved));
        if (count($words) === 12
            && in_array($words[0], [self::RUNNING, self::IDLE], true)
            && in_array($words[3], [self::AFFILIATES, self::JOINED], true)
            && in_array($words[5], [self::NO_TARGET, self::AFFILIATES, self::JOINED], true)
            && in_array($words[7], ['0', '1'], true)
            && self::allDigits([$words[1], $words[2], $words[4], $words[6], $words[8], $words[9], $words[10], $words[11]])
        ) {
            return new self(
                $words[0],
                (int) $words[1],
                (int) $words[2],
                $words[3],
                (int) $words[4],
                $words[5],
                (int) $words[6],
                $words[7] === '1',
                (int) $words[8],
                (int) $words[9],
                (int) $words[10],
                (int) $words[11],
            );
        }

        return new self(self::IDLE, 0, 0, self::AFFILIATES, 0, self::NO_TARGET, 0, false, 0, 0, 0, 0);
    }

    public function toString(): string
    {
        return implode(' ', [
            $this->state,
            $this->saves,
            $this->heldUntil,
            $this->stage,
            $this->lastId,
            $this->targetStage,
            $this->targetId,
            $this->inFlight ? '1' : '0',
            $this->cuts,
            $this->affiliatesDone,
            $this->joinedDone,
            $this->started,
        ]);
    }

    public function isRunning(): bool
    {
        return $this->state === self::RUNNING;
    }

    /** True when $stage / $id is the target record and it has been cut off on $times times. */
    public function cutOffOn(string $stage, int $id, int $times): bool
    {
        return $this->isTarget($stage, $id) && $this->cuts >= $times;
    }

    // -----------------------------------------------------------------------
    // The next state
    // -----------------------------------------------------------------------

    /** A new run, from the start of the affiliates. */
    public static function newRun(self $previous, int $now, int $holdUntil): self
    {
        return new self(
            self::RUNNING,
            $previous->saves + 1,
            $holdUntil,
            self::AFFILIATES,
            0,
            self::NO_TARGET,
            0,
            false,
            0,
            0,
            0,
            $now,
        );
    }

    /**
     * A call taking over a run part-way. $cutOff says the last call never let go
     * (its hold ran out): if it was checking the target, that counts as a cut. A
     * run let go normally (held until 0) never adds one.
     */
    public function takenOver(int $holdUntil, bool $cutOff): self
    {
        return $this->with(
            heldUntil: $holdUntil,
            inFlight: false,
            cuts: $cutOff && $this->inFlight ? $this->cuts + 1 : $this->cuts,
        );
    }

    /**
     * About to check $stage / $id: it becomes the target, in flight. Its cuts are
     * kept when it was already the target, and start again at 0 when it's a
     * different record (the old target was deleted or went pending). Moving on to
     * a new list starts that list's place at 0.
     */
    public function checking(string $stage, int $id, int $holdUntil): self
    {
        return $this->with(
            heldUntil: $holdUntil,
            stage: $stage,
            lastId: $stage === $this->stage ? $this->lastId : 0,
            targetStage: $stage,
            targetId: $id,
            inFlight: true,
            cuts: $this->isTarget($stage, $id) ? $this->cuts : 0,
        );
    }

    /** $stage / $id has been checked and its results saved: the place moves past it. */
    public function checked(string $stage, int $id, int $holdUntil): self
    {
        return $this->with(
            heldUntil: $holdUntil,
            stage: $stage,
            lastId: $id,
            targetStage: self::NO_TARGET,
            targetId: 0,
            inFlight: false,
            cuts: 0,
            affiliatesDone: $this->affiliatesDone + ($stage === self::AFFILIATES ? 1 : 0),
            joinedDone: $this->joinedDone + ($stage === self::JOINED ? 1 : 0),
        );
    }

    /** $stage / $id is skipped without a result: the place moves past it. */
    public function skipped(string $stage, int $id, int $holdUntil): self
    {
        return $this->with(
            heldUntil: $holdUntil,
            stage: $stage,
            lastId: $id,
            targetStage: self::NO_TARGET,
            targetId: 0,
            inFlight: false,
            cuts: 0,
        );
    }

    /**
     * The call lets go: the next call may carry on at once. The place, the target
     * and its cuts stay, so an error this call caught never counts as a cut, and
     * never wipes the cuts the target already had.
     */
    public function released(): self
    {
        return $this->with(heldUntil: 0, inFlight: false);
    }

    /** The run is done. The counts and start time stay, as a record of the last run. */
    public function finished(): self
    {
        return $this->with(
            state: self::IDLE,
            heldUntil: 0,
            targetStage: self::NO_TARGET,
            targetId: 0,
            inFlight: false,
            cuts: 0,
        );
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    private function isTarget(string $stage, int $id): bool
    {
        return $this->targetStage === $stage && $this->targetId === $id;
    }

    /** This state with the given changes and one more save. */
    private function with(
        ?string $state = null,
        ?int $heldUntil = null,
        ?string $stage = null,
        ?int $lastId = null,
        ?string $targetStage = null,
        ?int $targetId = null,
        ?bool $inFlight = null,
        ?int $cuts = null,
        ?int $affiliatesDone = null,
        ?int $joinedDone = null,
    ): self {
        return new self(
            $state ?? $this->state,
            $this->saves + 1,
            $heldUntil ?? $this->heldUntil,
            $stage ?? $this->stage,
            $lastId ?? $this->lastId,
            $targetStage ?? $this->targetStage,
            $targetId ?? $this->targetId,
            $inFlight ?? $this->inFlight,
            $cuts ?? $this->cuts,
            $affiliatesDone ?? $this->affiliatesDone,
            $joinedDone ?? $this->joinedDone,
            $this->started,
        );
    }

    /** @param list<string> $values */
    private static function allDigits(array $values): bool
    {
        foreach ($values as $value) {
            if (!ctype_digit($value)) {
                return false;
            }
        }

        return true;
    }
}
