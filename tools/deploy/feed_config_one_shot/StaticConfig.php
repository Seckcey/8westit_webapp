<?php

declare(strict_types=1);

namespace EightWest\MilepostFeedConfigOneShot;

use ParseError;
use RuntimeException;

/** @internal */
final class RepairFailure extends RuntimeException
{
    /** @param array<string,int|string|bool> $status */
    public function __construct(string $reason, public readonly array $status = [])
    {
        parent::__construct($reason);
    }
}

/** @internal */
final class PatchPlan
{
    public function __construct(
        public readonly string $before,
        public readonly string $after,
        public readonly int $offset,
        public readonly string $removed,
        public readonly string $inserted,
        public readonly string $kind,
    ) {
        $roundTrip = substr($after, 0, $offset)
            . $removed
            . substr($after, $offset + strlen($inserted));

        if (!hash_equals($before, $roundTrip)) {
            throw new RepairFailure('patch_round_trip_failed');
        }

        $expected = substr($before, 0, $offset)
            . $inserted
            . substr($before, $offset + strlen($removed));
        if (!hash_equals($after, $expected)) {
            throw new RepairFailure('patch_scope_invariant_failed');
        }
    }
}

/**
 * Focused, fail-closed parser for the repository-owned PHP-array config shape.
 * It deliberately supports only a top-level `return [ ... ];` and a direct
 * nested `suite_sso => [ ... ]` array. It never evaluates text to find the
 * patch location.
 */
/** @internal */
final class PhpArrayConfig
{
    /** @var list<array{id:int|string,text:string,start:int,end:int}> */
    private array $tokens;

    /** @var list<int> */
    private array $significant;

    private int $rootOpenSig;

    private int $rootCloseSig;

    private function __construct(private readonly string $bytes)
    {
        if ($bytes === '' || str_contains($bytes, "\0")) {
            throw new RepairFailure('config_bytes_invalid');
        }

        try {
            $rawTokens = token_get_all($bytes, TOKEN_PARSE);
        } catch (ParseError) {
            throw new RepairFailure('config_token_parse_failed');
        }

        $offset = 0;
        $this->tokens = [];
        foreach ($rawTokens as $rawToken) {
            if (is_array($rawToken)) {
                $id = $rawToken[0];
                $text = $rawToken[1];
            } else {
                $id = $rawToken;
                $text = $rawToken;
            }
            $length = strlen($text);
            $this->tokens[] = [
                'id' => $id,
                'text' => $text,
                'start' => $offset,
                'end' => $offset + $length,
            ];
            $offset += $length;
        }

        if ($offset !== strlen($bytes)) {
            throw new RepairFailure('config_token_offsets_invalid');
        }

        $this->significant = [];
        foreach ($this->tokens as $index => $token) {
            if (!$this->isTrivia($token['id'])) {
                $this->significant[] = $index;
            }
        }

        $returnPositions = [];
        foreach ($this->significant as $sigPosition => $tokenIndex) {
            if ($this->tokens[$tokenIndex]['id'] === T_RETURN) {
                $returnPositions[] = $sigPosition;
            }
        }
        if (count($returnPositions) !== 1) {
            throw new RepairFailure('config_return_shape_invalid');
        }

        $returnSig = $returnPositions[0];
        $this->assertSafePreamble($returnSig);
        $openSig = $returnSig + 1;
        if (!$this->sigTextIs($openSig, '[')) {
            throw new RepairFailure('config_root_array_literal_required');
        }
        $closeSig = $this->matchingBracket($openSig);

        $post = [];
        for ($i = $closeSig + 1, $n = count($this->significant); $i < $n; $i++) {
            $post[] = $this->sigToken($i);
        }
        if ($post === [] || array_shift($post)['text'] !== ';') {
            throw new RepairFailure('config_return_semicolon_required');
        }
        if ($post !== [] && $post[0]['id'] === T_CLOSE_TAG) {
            array_shift($post);
        }
        if ($post !== []) {
            throw new RepairFailure('config_trailing_code_refused');
        }

        $this->rootOpenSig = $openSig;
        $this->rootCloseSig = $closeSig;
    }

    public static function parse(string $bytes): self
    {
        return new self($bytes);
    }

    /**
     * Decode the return value without executing any PHP from the config.
     *
     * Only literal arrays, literal string/integer keys and literal scalar
     * values are supported. Production config which contains a function call,
     * variable, interpolation, constant, arithmetic or other expression is
     * deliberately refused instead of being evaluated by this controller.
     *
     * @return array<int|string,mixed>
     */
    public function staticArray(): array
    {
        return $this->staticArrayBetween($this->rootOpenSig, $this->rootCloseSig);
    }

    public function planAuthorizationFeedSecretPatch(string $secret, ?string $expectedState = null): PatchPlan
    {
        if ($secret === '' || strlen($secret) > 4096 || str_contains($secret, "\0")) {
            throw new RepairFailure('source_secret_invalid');
        }
        if ($expectedState !== null && !in_array($expectedState, ['missing', 'empty'], true)) {
            throw new RepairFailure('target_runtime_state_invalid');
        }

        $rootEntries = $this->parseEntries($this->rootOpenSig, $this->rootCloseSig);
        $suiteEntries = $this->entriesNamed($rootEntries, 'suite_sso');
        if (count($suiteEntries) !== 1) {
            throw new RepairFailure('suite_sso_shape_invalid');
        }

        $suiteEntry = $suiteEntries[0];
        [$suiteOpen, $suiteClose] = $this->directArrayValueBounds($suiteEntry);
        $nestedEntries = $this->parseEntries($suiteOpen, $suiteClose);
        if (count($this->entriesNamed($nestedEntries, 'token_algorithms')) !== 1) {
            throw new RepairFailure('token_algorithms_key_shape_invalid');
        }
        $targetEntries = $this->entriesNamed($nestedEntries, 'authorization_feed_secret');
        if (count($targetEntries) > 1) {
            throw new RepairFailure('authorization_feed_secret_duplicate');
        }
        if (($expectedState === 'missing' && count($targetEntries) !== 0)
            || ($expectedState === 'empty' && count($targetEntries) !== 1)) {
            throw new RepairFailure('authorization_feed_secret_token_runtime_mismatch');
        }

        $literal = var_export($secret, true);
        if (!is_string($literal) || $literal === '') {
            throw new RepairFailure('secret_literal_encoding_failed');
        }

        if (count($targetEntries) === 1) {
            $entry = $targetEntries[0];
            $valueSig = $entry['value'];
            if (count($valueSig) !== 1) {
                throw new RepairFailure('authorization_feed_secret_nonliteral_empty_refused');
            }
            $valueToken = $this->sigToken($valueSig[0]);
            if ($valueToken['id'] !== T_CONSTANT_ENCAPSED_STRING
                || !in_array($valueToken['text'], ["''", '""'], true)) {
                throw new RepairFailure('authorization_feed_secret_not_empty_literal');
            }

            $offset = $valueToken['start'];
            $removed = $valueToken['text'];
            $after = substr($this->bytes, 0, $offset)
                . $literal
                . substr($this->bytes, $valueToken['end']);

            return new PatchPlan(
                $this->bytes,
                $after,
                $offset,
                $removed,
                $literal,
                'replace_empty_literal',
            );
        }

        [$offset, $insertion] = $this->missingEntryInsertion(
            $suiteOpen,
            $suiteClose,
            $nestedEntries,
            "'authorization_feed_secret' => {$literal},"
        );
        $after = substr($this->bytes, 0, $offset)
            . $insertion
            . substr($this->bytes, $offset);

        return new PatchPlan(
            $this->bytes,
            $after,
            $offset,
            '',
            $insertion,
            'insert_missing_key',
        );
    }

    /**
     * @param list<array{key:list<int>,value:list<int>,start:int,end:int}> $entries
     * @return list<array{key:list<int>,value:list<int>,start:int,end:int}>
     */
    private function entriesNamed(array $entries, string $name): array
    {
        $matches = [];
        foreach ($entries as $entry) {
            if ($this->literalKeyName($entry['key']) === $name) {
                $matches[] = $entry;
            }
        }
        return $matches;
    }

    /**
     * @param array{key:list<int>,value:list<int>,start:int,end:int} $entry
     * @return array{0:int,1:int}
     */
    private function directArrayValueBounds(array $entry): array
    {
        $value = $entry['value'];
        if (count($value) < 2 || !$this->sigTextIs($value[0], '[')) {
            throw new RepairFailure('suite_sso_direct_array_required');
        }
        $close = $this->matchingBracket($value[0]);
        if ($close !== $value[count($value) - 1]) {
            throw new RepairFailure('suite_sso_value_shape_invalid');
        }
        return [$value[0], $close];
    }

    /**
     * @return list<array{key:list<int>,value:list<int>,start:int,end:int}>
     */
    private function parseEntries(int $openSig, int $closeSig): array
    {
        $entries = [];
        $entryStart = $openSig + 1;
        $arrow = null;
        $stack = [];

        for ($sig = $openSig + 1; $sig < $closeSig; $sig++) {
            $text = $this->sigToken($sig)['text'];
            if (in_array($text, ['[', '(', '{'], true)) {
                $stack[] = $text;
                continue;
            }
            if (in_array($text, [']', ')', '}'], true)) {
                if ($stack === [] || !$this->bracketsMatch(array_pop($stack), $text)) {
                    throw new RepairFailure('config_nested_brackets_invalid');
                }
                continue;
            }
            if ($stack !== []) {
                continue;
            }
            if ($text === '=>') {
                if ($arrow !== null) {
                    throw new RepairFailure('config_entry_arrow_ambiguous');
                }
                $arrow = $sig;
                continue;
            }
            if ($text === ',') {
                if ($sig === $entryStart) {
                    throw new RepairFailure('config_empty_entry_invalid');
                }
                $entries[] = $this->makeEntry($entryStart, $sig - 1, $arrow);
                $entryStart = $sig + 1;
                $arrow = null;
            }
        }

        if ($stack !== []) {
            throw new RepairFailure('config_nested_brackets_unclosed');
        }
        if ($entryStart < $closeSig) {
            $entries[] = $this->makeEntry($entryStart, $closeSig - 1, $arrow);
        }

        return $entries;
    }

    /**
     * @return array{key:list<int>,value:list<int>,start:int,end:int}
     */
    private function makeEntry(int $startSig, int $endSig, ?int $arrowSig): array
    {
        if ($arrowSig === null) {
            return [
                'key' => [],
                'value' => range($startSig, $endSig),
                'start' => $startSig,
                'end' => $endSig,
            ];
        }
        if ($arrowSig <= $startSig || $arrowSig >= $endSig) {
            throw new RepairFailure('config_entry_arrow_invalid');
        }
        return [
            'key' => range($startSig, $arrowSig - 1),
            'value' => range($arrowSig + 1, $endSig),
            'start' => $startSig,
            'end' => $endSig,
        ];
    }

    /** @return array<int|string,mixed> */
    private function staticArrayBetween(int $openSig, int $closeSig): array
    {
        $result = [];
        $nextListIndex = 0;
        foreach ($this->parseEntries($openSig, $closeSig) as $entry) {
            if ($entry['key'] === []) {
                $key = $nextListIndex;
            } else {
                $key = $this->staticKey($entry['key']);
            }
            if (array_key_exists($key, $result)) {
                throw new RepairFailure('config_duplicate_literal_key_refused');
            }
            $result[$key] = $this->staticValue($entry['value']);
            if (is_int($key) && $key >= $nextListIndex) {
                $nextListIndex = $key + 1;
            }
        }
        return $result;
    }

    /** @param list<int> $positions */
    private function staticKey(array $positions): int|string
    {
        if (count($positions) !== 1) {
            throw new RepairFailure('config_dynamic_key_refused');
        }
        $token = $this->sigToken($positions[0]);
        if ($token['id'] === T_CONSTANT_ENCAPSED_STRING) {
            return $this->decodeStringLiteral($token['text']);
        }
        if ($token['id'] === T_LNUMBER
            && preg_match('/^(?:0|[1-9][0-9]*)$/D', $token['text']) === 1) {
            $value = filter_var($token['text'], FILTER_VALIDATE_INT);
            if (is_int($value)) {
                return $value;
            }
        }
        throw new RepairFailure('config_dynamic_key_refused');
    }

    /** @param list<int> $positions */
    private function staticValue(array $positions): mixed
    {
        if ($positions === []) {
            throw new RepairFailure('config_literal_value_required');
        }
        if ($this->sigTextIs($positions[0], '[')) {
            $close = $this->matchingBracket($positions[0]);
            if ($close !== $positions[count($positions) - 1]) {
                throw new RepairFailure('config_executable_expression_refused');
            }
            return $this->staticArrayBetween($positions[0], $close);
        }
        if (count($positions) !== 1) {
            throw new RepairFailure('config_executable_expression_refused');
        }
        $token = $this->sigToken($positions[0]);
        if ($token['id'] === T_CONSTANT_ENCAPSED_STRING) {
            return $this->decodeStringLiteral($token['text']);
        }
        if ($token['id'] === T_LNUMBER
            && preg_match('/^(?:0|[1-9][0-9]*)$/D', $token['text']) === 1) {
            $value = filter_var($token['text'], FILTER_VALIDATE_INT);
            if (is_int($value)) {
                return $value;
            }
            throw new RepairFailure('config_integer_literal_invalid');
        }
        if ($token['id'] === T_STRING) {
            return match (strtolower($token['text'])) {
                'true' => true,
                'false' => false,
                'null' => null,
                default => throw new RepairFailure('config_executable_expression_refused'),
            };
        }
        throw new RepairFailure('config_executable_expression_refused');
    }

    private function decodeStringLiteral(string $literal): string
    {
        if (strlen($literal) < 2) {
            throw new RepairFailure('config_string_literal_invalid');
        }
        $quote = $literal[0];
        if ($literal[strlen($literal) - 1] !== $quote || ($quote !== "'" && $quote !== '"')) {
            throw new RepairFailure('config_string_literal_invalid');
        }
        $body = substr($literal, 1, -1);
        if ($quote === "'") {
            $decoded = '';
            for ($i = 0, $length = strlen($body); $i < $length; $i++) {
                if ($body[$i] === '\\' && $i + 1 < $length
                    && ($body[$i + 1] === '\\' || $body[$i + 1] === "'")) {
                    $decoded .= $body[++$i];
                } else {
                    $decoded .= $body[$i];
                }
            }
            return $decoded;
        }

        $decoded = '';
        for ($i = 0, $length = strlen($body); $i < $length; $i++) {
            $character = $body[$i];
            if ($character === '$') {
                throw new RepairFailure('config_string_interpolation_refused');
            }
            if ($character !== '\\') {
                $decoded .= $character;
                continue;
            }
            if (++$i >= $length) {
                throw new RepairFailure('config_string_literal_invalid');
            }
            $escape = $body[$i];
            if ($escape === 'x' || $escape === 'u' || ($escape >= '0' && $escape <= '7')) {
                throw new RepairFailure('config_string_escape_refused');
            }
            $decoded .= match ($escape) {
                'n' => "\n",
                'r' => "\r",
                't' => "\t",
                'v' => "\v",
                'e' => "\x1b",
                'f' => "\f",
                '\\', '"', '$' => $escape,
                default => '\\' . $escape,
            };
        }
        return $decoded;
    }

    /** @param list<int> $keySig */
    private function literalKeyName(array $keySig): ?string
    {
        if (count($keySig) !== 1) {
            return null;
        }
        $token = $this->sigToken($keySig[0]);
        if ($token['id'] !== T_CONSTANT_ENCAPSED_STRING) {
            return null;
        }
        $single = "'";
        $double = '"';
        if ($token['text'] === $single . 'suite_sso' . $single
            || $token['text'] === $double . 'suite_sso' . $double) {
            return 'suite_sso';
        }
        if ($token['text'] === $single . 'authorization_feed_secret' . $single
            || $token['text'] === $double . 'authorization_feed_secret' . $double) {
            return 'authorization_feed_secret';
        }
        if ($token['text'] === $single . 'token_algorithms' . $single
            || $token['text'] === $double . 'token_algorithms' . $double) {
            return 'token_algorithms';
        }
        return null;
    }

    /**
     * @param list<array{key:list<int>,value:list<int>,start:int,end:int}> $entries
     * @return array{0:int,1:string}
     */
    private function missingEntryInsertion(
        int $openSig,
        int $closeSig,
        array $entries,
        string $entryText,
    ): array {
        $close = $this->sigToken($closeSig);
        $closeOffset = $close['start'];
        $eol = str_contains($this->bytes, "\r\n") ? "\r\n" : "\n";

        $lineStart = strrpos(substr($this->bytes, 0, $closeOffset), "\n");
        $lineStart = $lineStart === false ? 0 : $lineStart + 1;
        $closeIndent = substr($this->bytes, $lineStart, $closeOffset - $lineStart);
        $closeOnOwnLine = $lineStart > 0 && preg_match('/^[ \t]*$/D', $closeIndent) === 1;

        $entryIndent = $closeIndent . '    ';
        if ($entries !== []) {
            $first = $this->sigToken($entries[0]['start']);
            $firstLineStart = strrpos(substr($this->bytes, 0, $first['start']), "\n");
            $firstLineStart = $firstLineStart === false ? 0 : $firstLineStart + 1;
            $candidate = substr($this->bytes, $firstLineStart, $first['start'] - $firstLineStart);
            if (preg_match('/^[ \t]+$/D', $candidate) === 1) {
                $entryIndent = $candidate;
            }
        }

        if ($closeOnOwnLine) {
            if ($entries === []) {
                return [$lineStart, $entryIndent . $entryText . $eol];
            }

            $last = $this->sigToken($entries[count($entries) - 1]['end']);
            $between = substr($this->bytes, $last['end'], $closeOffset - $last['end']);
            $hasTrailingComma = preg_match('/^\s*,/D', $between) === 1;
            if ($hasTrailingComma) {
                return [$lineStart, $entryIndent . $entryText . $eol];
            }

            return [
                $last['end'],
                ',' . $eol . $entryIndent . $entryText,
            ];
        }

        if ($entries === []) {
            return [$closeOffset, $entryText];
        }

        $last = $this->sigToken($entries[count($entries) - 1]['end']);
        $between = substr($this->bytes, $last['end'], $closeOffset - $last['end']);
        $prefix = preg_match('/^\s*,/D', $between) === 1 ? ' ' : ', ';
        return [$closeOffset, $prefix . $entryText];
    }

    private function matchingBracket(int $openSig): int
    {
        $open = $this->sigToken($openSig)['text'];
        $close = match ($open) {
            '[' => ']',
            '(' => ')',
            '{' => '}',
            default => throw new RepairFailure('config_open_bracket_required'),
        };
        $depth = 0;
        for ($sig = $openSig, $n = count($this->significant); $sig < $n; $sig++) {
            $text = $this->sigToken($sig)['text'];
            if ($text === $open) {
                $depth++;
            } elseif ($text === $close) {
                $depth--;
                if ($depth === 0) {
                    return $sig;
                }
            }
        }
        throw new RepairFailure('config_bracket_unclosed');
    }

    private function assertSafePreamble(int $returnSig): void
    {
        if ($returnSig === 0) {
            return;
        }
        $tokens = [];
        for ($sig = 0; $sig < $returnSig; $sig++) {
            $tokens[] = $this->sigToken($sig);
        }
        if (count($tokens) !== 7
            || $tokens[0]['id'] !== T_DECLARE
            || $tokens[1]['text'] !== '('
            || $tokens[2]['id'] !== T_STRING
            || strtolower($tokens[2]['text']) !== 'strict_types'
            || $tokens[3]['text'] !== '='
            || $tokens[4]['id'] !== T_LNUMBER
            || $tokens[4]['text'] !== '1'
            || $tokens[5]['text'] !== ')'
            || $tokens[6]['text'] !== ';') {
            throw new RepairFailure('config_preamble_invalid');
        }
    }

    private function bracketsMatch(string $open, string $close): bool
    {
        return ($open === '[' && $close === ']')
            || ($open === '(' && $close === ')')
            || ($open === '{' && $close === '}');
    }

    /** @return array{id:int|string,text:string,start:int,end:int} */
    private function sigToken(int $sigPosition): array
    {
        if (!array_key_exists($sigPosition, $this->significant)) {
            throw new RepairFailure('config_token_position_invalid');
        }
        return $this->tokens[$this->significant[$sigPosition]];
    }

    private function sigTextIs(int $sigPosition, string $text): bool
    {
        return $this->sigToken($sigPosition)['text'] === $text;
    }

    private function isTrivia(int|string $id): bool
    {
        return is_int($id) && in_array($id, [
            T_WHITESPACE,
            T_COMMENT,
            T_DOC_COMMENT,
            T_OPEN_TAG,
            T_OPEN_TAG_WITH_ECHO,
        ], true);
    }
}

/** @internal */
final class ConfigContract
{
    public static function idFeedSigningSecret(array $config): string
    {
        return self::nestedSecret($config, 'suite', 'sso_secret', 'id_secret_shape_invalid');
    }

    public static function targetStateBefore(array $config): string
    {
        $suite = self::suiteSsoWithRs256Only($config);
        if (array_key_exists('sso_secret', $suite)) {
            throw new RepairFailure('target_legacy_sso_secret_present');
        }
        if (!array_key_exists('authorization_feed_secret', $suite)) {
            return 'missing';
        }
        if ($suite['authorization_feed_secret'] !== '') {
            throw new RepairFailure('target_authorization_feed_secret_not_empty');
        }
        return 'empty';
    }

    public static function assertTargetAfter(array $config, string $expectedSecret): void
    {
        $suite = self::suiteSsoWithRs256Only($config);
        if (array_key_exists('sso_secret', $suite)) {
            throw new RepairFailure('target_legacy_sso_secret_present');
        }
        if (!array_key_exists('authorization_feed_secret', $suite)
            || !is_string($suite['authorization_feed_secret'])
            || !hash_equals($expectedSecret, $suite['authorization_feed_secret'])) {
            throw new RepairFailure('target_authorization_feed_secret_after_invalid');
        }
    }

    private static function suiteSsoWithRs256Only(array $config): array
    {
        if (!array_key_exists('suite_sso', $config) || !is_array($config['suite_sso'])) {
            throw new RepairFailure('target_suite_sso_shape_invalid');
        }
        $suite = $config['suite_sso'];
        if (!array_key_exists('token_algorithms', $suite)
            || !is_array($suite['token_algorithms'])
            || !array_is_list($suite['token_algorithms'])
            || $suite['token_algorithms'] !== ['RS256']) {
            throw new RepairFailure('target_token_algorithms_not_rs256_only');
        }
        return $suite;
    }

    private static function nestedSecret(
        array $config,
        string $section,
        string $key,
        string $error,
    ): string {
        if (!array_key_exists($section, $config)
            || !is_array($config[$section])
            || !array_key_exists($key, $config[$section])
            || !is_string($config[$section][$key])) {
            throw new RepairFailure($error);
        }
        $secret = $config[$section][$key];
        if (strlen($secret) < 32 || strlen($secret) > 4096 || str_contains($secret, "\0")) {
            throw new RepairFailure($error);
        }
        return $secret;
    }
}

/**
 * One public operation for the one-shot repair lane.
 *
 * The returned after_bytes necessarily contains the purpose-specific secret
 * because those are the bytes to stage. The secret is never returned as a
 * separate field, and failures contain closed reason codes only.
 */
final class StaticConfig
{
    private function __construct()
    {
    }

    /**
     * @return array{
     *   before_sha256:string,
     *   after_sha256:string,
     *   patch_kind:string,
     *   after_bytes:string
     * }
     */
    public static function planAuthorizationFeedSecret(
        string $idBytes,
        string $targetBytes,
    ): array {
        $idConfig = PhpArrayConfig::parse($idBytes)->staticArray();
        $secret = ConfigContract::idFeedSigningSecret($idConfig);
        unset($idConfig);

        $targetParser = PhpArrayConfig::parse($targetBytes);
        $targetConfig = $targetParser->staticArray();
        $targetState = ConfigContract::targetStateBefore($targetConfig);
        unset($targetConfig);

        $patch = $targetParser->planAuthorizationFeedSecretPatch($secret, $targetState);
        $afterConfig = PhpArrayConfig::parse($patch->after)->staticArray();
        ConfigContract::assertTargetAfter($afterConfig, $secret);
        unset($afterConfig);

        $result = [
            'before_sha256' => hash('sha256', $targetBytes),
            'after_sha256' => hash('sha256', $patch->after),
            'patch_kind' => $patch->kind,
            'after_bytes' => $patch->after,
        ];
        unset($secret, $patch);

        return $result;
    }
}
