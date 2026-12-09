<?php
declare(strict_types=1);

function westy_restart_signal_fields(): array
{
    $bool=['type'=>'boolean'];
    return [
        'workstation'=>$bool,'cbs_pending'=>$bool,'wu_pending'=>$bool,'file_renames'=>$bool,'rename_pending'=>$bool,
        'uptime_days'=>['type'=>'integer','min'=>0,'max'=>9999],
    ];
}

function westy_case_parse_line(string $marker, mixed $kind, ?array $fields, string $ruleKey, ?string $output): array
{
    $none = ['values'=>null, 'json'=>null, 'sha256'=>null];
    $invalid = ['state'=>'invalid'] + $none;
    $output = (string)$output;
    if (str_starts_with($output, "\xEF\xBB\xBF")) $output = substr($output, 3);
    $start = strspn($output, "\r\n");
    $end = strpos($output, "\n", $start);
    $line = substr($output, $start, ($end === false ? strlen($output) : $end) - $start);
    if (str_ends_with($line, "\r")) $line = substr($line, 0, -1);
    if (!str_starts_with($line, $marker)) return ['state'=>'missing'] + $none;

    if ($fields === null || strlen($line) > 2048) return $invalid;
    $json = substr($line, strlen($marker));
    try {
        $reported = json_decode($json, true, 2, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        return $invalid;
    }
    if (!is_array($reported)) return $invalid;
    $values = [];
    foreach ($fields as $key=>$field) {
        $value = $reported[$key] ?? null;
        $accepted = match ($field['type']) {
            'integer' => is_int($value) && $value >= $field['min'] && $value <= $field['max'],
            'boolean' => is_bool($value),
            'string' => is_string($value)
                && (!isset($field['enum']) || in_array($value, $field['enum'], true))
                && (!isset($field['pattern']) || preg_match($field['pattern'], $value) === 1)
                && (!isset($field['rule_instance']) || $value === (explode(':', $ruleKey, 2)[1] ?? null)),
            default => false,
        };
        if (!$accepted) return $invalid;
        $values[$key] = $value;
    }
    if (in_array($kind, ['system_temp_space','component_cleanup','compact_os','data_drive_recycle'], true) && $values['free_bytes'] > $values['size_bytes']) return $invalid;
    if ($kind === 'compact_os' && (($values['decision'] === 'act') !== ($values['reason'] === 'act')
        || ($values['decision'] === 'act' && (!$values['workstation'] || !$values['on_ac'] || $values['cpu_class'] !== 'standard'
            || $values['state'] !== 'not_compact' || $values['estimate_bytes'] < 1073741824)))) return $invalid;
    // One comparison rejects extra, repeated or reordered keys, whitespace and escaped spellings.
    $canonical = json_encode($values, JSON_THROW_ON_ERROR);
    if ($canonical !== $json) return $invalid;
    return ['state'=>'captured', 'values'=>$values, 'json'=>$canonical, 'sha256'=>hash('sha256', $canonical)];
}
