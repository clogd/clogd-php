<?php

declare(strict_types=1);

namespace Clogd;

use Clogd\Extension\Condition;
use Clogd\Extension\SpansExtension;
use Clogd\Internal\ChannelMatch;
use Clogd\Internal\Parser;
use Clogd\Internal\Rule;

final class Filter
{
    /** The top of the scale: the last severity of the FATAL band. */
    private const HIGHEST = 24;

    /** @var list<Rule> most specific first */
    private array $rules;

    /** @var array<string, array{Rule, list<Rule>}> channel => [static rule (or the default), rules with conditions] */
    private array $cache = [];

    private readonly Rule $defaultRule;

    /** The rule that passes nothing: for a channel that a channel veto drops. */
    private readonly Rule $offRule;

    /** @var list<ChannelMatch> vetoes that test the channel alone */
    private array $channelVetoes = [];

    /** @var list<list<list<Condition>>> every other veto */
    private array $vetoes = [];

    /** Whether a rule or veto reads more than the level and the channel; decided once. */
    private readonly bool $needsRecord;

    /**
     * @param array{int, int} $default the default level range
     * @param list<Rule> $rules
     * @param list<list<list<Condition>>> $vetoes
     */
    private function __construct(
        private readonly array $default,
        array $rules,
        array $vetoes,
        private readonly ?SpansExtension $spans = null,
        private readonly ?string $separator = null,
    ) {
        // Most specific first; each rule's specificity is computed once, not per comparison.
        $keys = array_map(static fn(Rule $rule): array => $rule->specificity(), $rules);
        uksort($rules, static fn(int $a, int $b): int => $keys[$b] <=> $keys[$a]);
        $this->rules = array_values($rules);
        $this->defaultRule = new Rule(null, [], $default[0], -1, $default[1]);
        $this->offRule = new Rule(null, [], Level::Off->value, -1);
        foreach ($vetoes as $blocks) {
            foreach ($blocks as $conditions) {
                $conditions = array_map(
                    static fn(Condition $c): Condition => $c instanceof ChannelMatch ? $c->withSeparator($separator) : $c,
                    $conditions,
                );
                if (count($conditions) === 1 && $conditions[0] instanceof ChannelMatch) {
                    $this->channelVetoes[] = $conditions[0];
                } else {
                    $this->vetoes[] = [$conditions];
                }
            }
        }
        $this->needsRecord = $this->vetoes !== []
            || array_filter($this->rules, static fn(Rule $rule): bool => $rule->conditions !== []) !== [];
    }

    /**
     * @param list<array{variable: string, directive: string}> $directives in order: LOG_LEVEL, then the sink's directives
     * @param list<list<list<Condition>>> $patternVetoes from the exclude variables and the global includes
     * @param list<Condition> $includes "template does not match P" conditions from this sink's include variables
     * @param SpansExtension|null $spans the Spans profile: without it, records are matched without their spans
     * @param string|null $separator the channel hierarchy separator; null = flat channels
     *
     * @return self|null null when a directive is blocked: the sink must not be built
     */
    public static function compile(array $directives, Parser $parser, array $patternVetoes, array $includes, ?SpansExtension $spans = null, ?string $separator = null): ?self
    {
        $blocked = false;
        $default = [Level::Warning->value, PHP_INT_MAX];
        $rules = [];
        $vetoes = $patternVetoes;
        $order = 0;

        foreach ($directives as $directive) {
            [$lead, $resolved, $directiveVetoes, $directiveIncludes, $directiveBlocked] = $parser->directive($directive['directive'], $directive['variable']);
            $blocked = $blocked || $directiveBlocked;
            if ($lead !== null) {
                $default = $lead; // the last default wins
            }
            foreach ($resolved as [$channel, $conditions, [$level, $below], $literal]) {
                $rules[] = new Rule($channel, $conditions, $level, $order++, $below, $literal);
            }
            array_push($vetoes, ...$directiveVetoes);
            array_push($includes, ...$directiveIncludes);
        }

        // "~P" items and the sink's include variables are OR'd: drop records that match none.
        if ($includes !== []) {
            $vetoes[] = [$includes];
        }

        return $blocked ? null : new self($default, $rules, $vetoes, $spans, $separator);
    }

    /**
     * Decides whether a record passes: rules, then vetoes.
     *
     * Call it after the adapter's processors have run.
     */
    public function allows(Record $record): bool
    {
        // A severity outside 1-24 counts as the nearest end of the scale, so off drops it. Inline
        // comparisons and the cache read directly: each call costs more than the check itself.
        $level = $record->level();
        $level = $level < 1 ? 1 : ($level > self::HIGHEST ? self::HIGHEST : $level);
        $channel = $record->channel();
        [$static, $conditionRules] = $this->cache[$channel] ?? $this->forChannel($channel);

        // Fast path: nothing for this channel reads a field, so the level decides alone.
        if ($conditionRules === []) {
            if ($level < $static->level || $level >= $static->below) {
                return false;
            }
            if ($this->vetoes === []) {
                return true;
            }
        }

        $lookup = $this->lookup($record);
        $chosen = $static;
        foreach ($conditionRules as $rule) {
            if (self::all($rule->conditions, $lookup)) {
                $chosen = $rule;
                break;
            }
        }
        if (!$chosen->passes($level)) {
            return false;
        }

        foreach ($this->vetoes as $blocks) {
            foreach ($blocks as $conditions) {
                if (self::all($conditions, $lookup)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Tells whether any rule could let this level through: a cheap upper bound.
     *
     * It reads no fields, so it needs no Record.
     */
    public function mayAllow(int $level, string $channel): bool
    {
        $level = $level < 1 ? 1 : ($level > self::HIGHEST ? self::HIGHEST : $level); // as in allows()
        [$static, $conditionRules] = $this->cache[$channel] ?? $this->forChannel($channel);
        if ($level >= $static->level && $level < $static->below) {
            return true;
        }
        foreach ($conditionRules as $rule) {
            if ($level >= $rule->level && $level < $rule->below) {
                return true;
            }
        }
        return false;
    }

    /**
     * Tells whether the filter needs a Record to decide.
     *
     * False when no rule has conditions and the only vetoes are channel vetoes: then mayAllow() is the
     * whole decision, and an adapter can skip building a Record (and running processors) for it.
     */
    public function needsRecord(): bool
    {
        return $this->needsRecord;
    }

    /** Tells whether no record can pass; then the sink MUST NOT be built. */
    public function isOff(): bool
    {
        $allOff = $this->default[0] >= Level::Off->value;
        foreach ($this->rules as $rule) {
            $allOff = $allOff && $rule->level >= Level::Off->value;
        }
        return $allOff;
    }

    /** Returns the lowest severity any rule can pass, for adapters as a cheap global threshold. */
    public function floor(): int
    {
        $floor = $this->default[0];
        foreach ($this->rules as $rule) {
            $floor = min($floor, $rule->level);
        }
        return $floor;
    }

    /** @return array{Rule, list<Rule>} */
    private function forChannel(string $channel): array
    {
        if (isset($this->cache[$channel])) {
            return $this->cache[$channel];
        }

        foreach ($this->channelVetoes as $veto) {
            if ($veto->matchesChannel($channel)) { // carries the separator
                return $this->cache[$channel] = [$this->offRule, []];
            }
        }

        $conditionRules = [];
        $static = $this->defaultRule;

        // Rules with conditions sort before all static rules, so the first static match is the most specific.
        foreach ($this->rules as $rule) {
            if (!$rule->matchesChannel($channel, $this->separator)) {
                continue;
            }
            if ($rule->conditions !== []) {
                $conditionRules[] = $rule;
                continue;
            }
            $static = $rule;
            break;
        }

        return $this->cache[$channel] = [$static, $conditionRules];
    }

    /**
     * Returns the lookup for one record.
     *
     * The core's keys come from the Record methods, then the record's own fields. The Spans profile
     * adds the spans around the record, for span conditions.
     */
    private function lookup(Record $record): \Closure
    {
        $own = static fn(string $field): mixed => match ($field) {
            Condition::CHANNEL => $record->channel(),
            Condition::TEMPLATE => $record->template() ?? $record->message(),
            default => $record->field($field),
        };
        return $this->spans?->lookup($record, $own) ?? $own;
    }

    /** @param list<Condition> $conditions */
    private static function all(array $conditions, \Closure $lookup): bool
    {
        foreach ($conditions as $condition) {
            if (!$condition->matches($lookup)) {
                return false;
            }
        }
        return true;
    }
}
