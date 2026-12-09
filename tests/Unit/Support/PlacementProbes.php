<?php

declare(strict_types=1);

namespace Luster\Tests\Unit\Support;

use FilesystemIterator;
use Luster\Support\TemplateCheck\Finding;
use Luster\Support\TemplateCheck\TemplateCatalog;
use Luster\Support\TemplateCheck\TemplateChecker;
use Luster\Support\TemplateCheck\TemplateProfile;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Probes for the placement test: «N:{token}» or «N:{if_x}a{/if_x}», one for each token
 * at each place in a template. The renderer leaves probe N as typed when a copy of it in
 * its HTML still holds a "{"; the checker, when a Problem sits inside the probe, or the
 * probe is inside a block the checker says is never filled at all (but for a page token:
 * the renderer fills those everywhere, that block included).
 */
final class PlacementProbes
{
    /** Problems on a block's opening tag that are about the whole block. */
    private const WHOLE_BLOCK = ['second_loop'];

    /** @var array<int, string> */
    private array $list = [];

    /**
     * Every value and condition a profile knows, wherever it's filled: the page's, the
     * early ones, and every loop's.
     *
     * @return array{list<string>, list<string>} the values, then the conditions
     */
    public static function names(TemplateProfile $profile): array
    {
        $values     = [...$profile->values, ...$profile->earlyValues];
        $conditions = [...$profile->conditions, ...$profile->earlyConditions];
        foreach ($profile->loops as $loop) {
            $values     = [...$values, ...$loop->values];
            $conditions = [...$conditions, ...$loop->conditions];
        }
        return [array_values(array_unique($values)), array_values(array_unique($conditions))];
    }

    /**
     * Every name this profile doesn't know at all, as a value and as a condition: what the
     * catalog knows for other templates, and every name the code that draws pages writes
     * (namesInCode()), and $also. The checker says each of them is left as typed, wherever it is.
     *
     * @param list<string> $also more names to try, such as the tokens a listing's own fields fill
     * @return array{list<string>, list<string>} the values, then the conditions
     */
    public static function others(TemplateProfile $profile, array $also = []): array
    {
        $values     = [...self::namesInCode(), ...$also];
        $conditions = [...self::namesInCode(), ...$also];
        foreach (TemplateCatalog::keys() as $key) {
            [$v, $c]    = self::names(TemplateCatalog::profile($key));
            $values     = [...$values, ...$v];
            $conditions = [...$conditions, ...$c];
        }
        [$ownValues, $ownConditions] = self::names($profile);
        return [
            array_values(array_diff(array_unique($values), $ownValues)),
            array_values(array_diff(array_unique($conditions), $ownConditions)),
        ];
    }

    /**
     * A probe for each of these values and conditions.
     *
     * @param list<string> $values
     * @param list<string> $conditions
     */
    public function all(array $values, array $conditions): string
    {
        $probes = '';
        foreach ($values as $value) {
            $probes .= $this->one('{' . $value . '}');
        }
        foreach ($conditions as $condition) {
            $probes .= $this->one('{if_' . $condition . '}a{/if_' . $condition . '}');
        }
        return $probes;
    }

    /** One probe, around any text. */
    public function one(string $body): string
    {
        $n              = count($this->list);
        $this->list[$n] = $body;
        return "«{$n}:{$body}»";
    }

    /**
     * How the renderer and the checker compare on a template made of these probes.
     *
     * @param list<string> $drawings every drawing of $template by the real renderer
     * @return array{disagree: list<string>, typed: list<string>, unseen: list<string>}
     *         the probes they disagree on (who says what), the probes the renderer left
     *         as typed, and the probes in no drawing at all
     */
    public function compare(TemplateProfile $profile, string $template, array $drawings): array
    {
        $typedByRenderer = [];
        $seen            = [];
        foreach ($drawings as $html) {
            preg_match_all('/«(\d+):(.*?)»/s', $html, $matches, PREG_SET_ORDER);
            foreach ($matches as [, $n, $body]) {
                $seen[(int) $n] = true;
                if (str_contains($body, '{')) {
                    $typedByRenderer[(int) $n] = true;
                }
            }
        }

        $spans = [];
        preg_match_all('/«(\d+):.*?»/s', $template, $matches, PREG_OFFSET_CAPTURE);
        foreach ($matches[1] as $i => [$n, $offset]) {
            $spans[(int) $n] = [$offset, $matches[0][$i][1] + strlen($matches[0][$i][0])];
        }

        $page = static function (string $body) use ($profile): bool {
            if (preg_match('/^\{if_([a-z0-9_]+)\}/', $body, $m) === 1) {
                return $profile->isPageCondition($m[1]);
            }
            return preg_match('/^\{([a-z0-9_]+)\}$/', $body, $m) === 1 && $profile->isPageValue($m[1]);
        };
        $typedByChecker = [];
        foreach (TemplateChecker::checkProfile($profile, $template) as $finding) {
            if ($finding->level !== Finding::PROBLEM || $finding->offset === null) {
                continue;
            }
            $blockEnd = null;
            if (in_array($finding->code, self::WHOLE_BLOCK, true)) {
                $close    = '{/' . substr($finding->text, 1);
                $at       = strpos($template, $close, $finding->offset);
                $blockEnd = $at === false ? strlen($template) : $at + strlen($close);
            }
            foreach ($spans as $n => [$from, $to]) {
                $inside  = $from <= $finding->offset && $finding->offset < $to;
                $inBlock = $blockEnd !== null && $finding->offset <= $from && $to <= $blockEnd && !$page($this->list[$n]);
                if ($inside || $inBlock) {
                    $typedByChecker[$n] = $finding->code;
                }
            }
        }

        $result = ['disagree' => [], 'typed' => [], 'unseen' => []];
        foreach ($this->list as $n => $body) {
            if (!isset($seen[$n])) {
                $result['unseen'][] = "#{$n} {$body}";
                continue;
            }
            $renderer = isset($typedByRenderer[$n]);
            $checker  = isset($typedByChecker[$n]);
            if ($renderer) {
                $result['typed'][] = $body;
            }
            if ($renderer !== $checker) {
                $result['disagree'][] = "#{$n} {$body}: the renderer " . ($renderer ? 'leaves it as typed' : 'fills it')
                    . ', the checker ' . ($checker ? 'says ' . $typedByChecker[$n] : 'says it\'s filled');
            }
        }
        return $result;
    }

    /**
     * Every name-like string in the code that draws pages (src/, but for the checker, and
     * public/embed/): each 'name' literal, and each name in a {name}, {if_name} or
     * {each_name} written in a literal. Any token a renderer fills is among them. Names
     * that start like a block tag (if_, each_) are left out: as a probe they'd be one.
     *
     * @return list<string>
     */
    private static function namesInCode(): array
    {
        static $names = null;
        if ($names !== null) {
            return $names;
        }
        $root  = dirname(__DIR__, 3);
        $files = glob($root . '/public/embed/*.php') ?: [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/src', FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === 'php' && !str_contains($file->getPathname(), 'TemplateCheck')) {
                $files[] = $file->getPathname();
            }
        }
        $found = [];
        foreach ($files as $file) {
            foreach (token_get_all((string) file_get_contents($file)) as $token) {
                if (!is_array($token) || $token[0] !== T_CONSTANT_ENCAPSED_STRING) {
                    continue;
                }
                $text = substr($token[1], 1, -1);
                if (preg_match('/^[a-z][a-z0-9_]{1,40}$/', $text) === 1) {
                    $found[$text] = true;
                }
                preg_match_all('/\{\/?(?:if_|each_)?([a-z][a-z0-9_]{1,40})\}/', $text, $matches);
                foreach ($matches[1] as $name) {
                    $found[$name] = true;
                }
            }
        }
        $found = array_filter($found, static fn(string $name): bool => preg_match('/^(?:if|each)_/', $name) !== 1, ARRAY_FILTER_USE_KEY);
        ksort($found);
        return $names = array_keys($found);
    }

    /**
     * The probes some drawing fills (a copy of it with no "{" left), and the probes no
     * drawing shows at all.
     *
     * @param list<string> $drawings every drawing of a template made of these probes
     * @return array{filled: list<string>, unseen: list<string>}
     */
    public function filled(array $drawings): array
    {
        $filled = [];
        $seen   = [];
        foreach ($drawings as $html) {
            preg_match_all('/«(\d+):(.*?)»/s', $html, $matches, PREG_SET_ORDER);
            foreach ($matches as [, $n, $body]) {
                $seen[(int) $n] = true;
                if (!str_contains($body, '{')) {
                    $filled[(int) $n] = true;
                }
            }
        }
        $result = ['filled' => [], 'unseen' => []];
        foreach ($this->list as $n => $body) {
            if (!isset($seen[$n])) {
                $result['unseen'][] = "#{$n} {$body}";
            } elseif (isset($filled[$n])) {
                $result['filled'][] = "#{$n} {$body}";
            }
        }
        return $result;
    }
}
