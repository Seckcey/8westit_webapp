<?php
/** Pure, closed-world wire contract. No identity or execution authority comes from a model. */
declare(strict_types=1);
const MP_DESKTOP_CONTRACT = 'westy-desktop-v1';
const MP_DESKTOP_CONTROL_V2 = 'westy-desktop-v2';
const MP_DESKTOP_SERVICE_PATH = '/api/svc/desktop_sessions.php';
const MP_DESKTOP_SERVICE_CONTEXT = 'safeharbor-desktop-sessions-v1';

final class DesktopRefused extends RuntimeException
{
    public function __construct(public readonly string $reason, public readonly int $status = 409)
    { parent::__construct($reason); }
}
function desktop_id(mixed $value): bool
{ return is_string($value) && preg_match('/\A[a-f0-9]{32}\z/D', $value) === 1; }
function desktop_keys(array $value, array $expected): bool
{ $keys = array_keys($value); sort($keys); sort($expected); return $keys === $expected; }
function desktop_text(mixed $value, int $limit, bool $empty = false): bool
{
    return is_string($value) && preg_match('//u', $value) === 1 && strlen($value) <= $limit
        && ($empty || trim($value) !== '') && preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $value) !== 1;
}
function desktop_origin(mixed $url): ?string
{
    if (!is_string($url) || strlen($url) > 2048 || preg_match('/[\x00-\x20\x7f\\\\]/', $url)) return null;
    $u = parse_url($url);
    if (!is_array($u) || ($u['scheme'] ?? '') !== 'https' || isset($u['user']) || isset($u['pass'])
        || (isset($u['port']) && $u['port'] !== 443) || !isset($u['host'])
        || filter_var($u['host'], FILTER_VALIDATE_IP) || !str_contains($u['host'], '.')
        || preg_match('/\A[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?\z/Di', $u['host']) !== 1) return null;
    return 'https://' . strtolower($u['host']);
}
function desktop_origins(mixed $values): array
{
    if (!is_array($values) || !array_is_list($values) || count($values) > 16) throw new DesktopRefused('invalid_origins',400);
    foreach ($values as $value) if (desktop_origin($value) !== $value) throw new DesktopRefused('invalid_origins',400);
    if (count(array_unique($values)) !== count($values)) throw new DesktopRefused('invalid_origins',400);
    return $values;
}
function desktop_browser_origin(mixed $url):?string
{
    if(!is_string($url)||strlen($url)>2048||preg_match('/[\x00-\x20\x7f\\\\]/',$url))return null;
    $uri=parse_url($url);
    if(!is_array($uri)||!in_array($uri['scheme']??null,['http','https'],true)||empty($uri['host'])||isset($uri['user'])||isset($uri['pass']))return null;
    $port=$uri['port']??null;$default=$uri['scheme']==='https'?443:80;
    return strtolower($uri['scheme'].'://'.$uri['host']).($port!==null&&$port!==$default?':'.$port:'');
}

/** Canonical framing uses UTF-8 byte lengths, null=-1:, no normalization. */
function desktop_action_fingerprint(array $action): string
{
    $fields = ['contract','action_id','session_id','task_id','epoch','observation_id','expires_at','kind',
        'window','process_id','x','y','amount','text','key','url','effect'];
    $v2=($action['contract']??null)===MP_DESKTOP_CONTROL_V2;
    if($v2)$fields=array_merge($fields,['review_decision','review_reason']);
    $wire = $v2?'wd2|':'wd1|';
    foreach ($fields as $field) {
        if (!array_key_exists($field, $action)) throw new DesktopRefused('invalid_action',400);
        $value = $action[$field];
        if ($value === null) { $wire .= '-1:'; continue; }
        if (!is_int($value) && !is_string($value)) throw new DesktopRefused('invalid_action',400);
        $text = (string)$value;
        if (preg_match('//u', $text) !== 1) throw new DesktopRefused('invalid_action',400);
        $wire .= strlen($text) . ':' . $text;
    }
    return hash('sha256', $wire);
}

/** Convert the model's exact nullable function arguments to the native wire DTO. */
function desktop_tool_action(array $input,bool $general=false): array
{
    if (!desktop_keys($input, ['kind','observation_id','x','y','amount','text','key','url','effect'])
        || !desktop_id($input['observation_id']) || !desktop_text($input['effect'],600)
        || !in_array($input['kind'], $general?['click','double_click','right_click','middle_click','type','key','scroll','focus','navigate']:['click','double_click','type','key','scroll','focus','navigate'], true))
        throw new DesktopRefused('invalid_action',400);
    $used = match ($input['kind']) {
        'click','double_click','right_click','middle_click' => ['x','y'], 'scroll' => ['x','y','amount'], 'type' => ['text'],
        'key' => ['key'], 'navigate' => ['url'], default => [],
    };
    foreach (['x','y','amount','text','key','url'] as $field) {
        if (!in_array($field,$used,true) && $input[$field] !== null) throw new DesktopRefused('invalid_action',400);
        if (in_array($field,['x','y','amount'],true)) {
            if (in_array($field,$used,true) && !is_int($input[$field])) throw new DesktopRefused('invalid_action',400);
            if ($input[$field] === null) $input[$field] = 0;
        }
    }
    if (in_array('x',$used,true) && ($input['x'] < 0 || $input['x'] > 7679 || $input['y'] < 0 || $input['y'] > 4319))
        throw new DesktopRefused('outside_target',400);
    if ($input['kind'] === 'scroll' && ($input['amount'] === 0 || $input['amount'] < -8 || $input['amount'] > 8))
        throw new DesktopRefused('invalid_scroll',400);
    // UTF-8 byte bound is deliberately at least as strict as the native UTF-16 bound.
    if ($input['kind'] === 'type' && !desktop_text($input['text'],2000)) throw new DesktopRefused('invalid_text',400);
    if ($input['kind'] === 'key' && !($general?desktop_key_chord($input['key']):in_array($input['key'], ['TAB','SHIFT+TAB','ENTER','ESC','UP','DOWN','LEFT','RIGHT',
        'HOME','END','PAGEUP','PAGEDOWN','BACKSPACE','CTRL+A'],true))) throw new DesktopRefused('unsupported_key',400);
    if ($input['kind'] === 'navigate' && ($general?desktop_browser_origin($input['url']):desktop_origin($input['url'])) === null) throw new DesktopRefused('navigation_not_allowed',400);
    return $input;
}

/** Ordinary Windows shortcuts, not a policy list of permitted applications. */
function desktop_key_chord(mixed $value):bool
{
    if(!is_string($value)||strlen($value)>64)return false;
    $parts=explode('+',$value);$key=array_pop($parts);
    if(count($parts)!==count(array_unique($parts))||array_diff($parts,['CTRL','SHIFT','ALT','WIN'])!==[])return false;
    return preg_match('/\A(?:[A-Z0-9]|F(?:[1-9]|1[0-9]|2[0-4])|TAB|ENTER|ESC|SPACE|UP|DOWN|LEFT|RIGHT|HOME|END|PAGEUP|PAGEDOWN|BACKSPACE|DELETE|INSERT|PRINTSCREEN|PAUSE|CAPSLOCK)\z/D',$key)===1;
}

/** Launch an executable directly in the signed-in user's session; no shell script wrapping. */
function desktop_launch_parameters(mixed $application,mixed $arguments):array
{
    if(!is_string($application)||$application===''||strlen($application)>2048
        ||preg_match('/[\x00-\x1f"<>|?*]/',$application)||!str_ends_with(strtolower($application),'.exe')
        ||!(preg_match('/\A[^:\\\\\/]+\z/D',$application)||preg_match('/\A[a-z]:[\\\\\/]/i',$application)||str_starts_with($application,'\\\\'))
        ||!is_array($arguments)||!array_is_list($arguments)||count($arguments)>64)throw new DesktopRefused('invalid_launch',400);
    $quoted=[];
    foreach($arguments as $argument){
        if(!is_string($argument)||preg_match('/[\x00-\x1f]/',$argument))throw new DesktopRefused('invalid_launch',400);
        // CommandLineToArgvW quoting: preserve empty strings, quotes and trailing backslashes.
        $out='"';$slashes=0;
        foreach(str_split($argument) as $character){
            if($character==='\\'){$slashes++;continue;}
            $out.=str_repeat('\\',$character==='"'?$slashes*2+1:$slashes).$character;$slashes=0;
        }
        $quoted[]=$out.str_repeat('\\',$slashes*2).'"';
    }
    $commandLine=implode(' ',$quoted);
    if(strlen($commandLine)>8192)throw new DesktopRefused('invalid_launch',400);
    return ['application'=>$application,'arguments'=>$arguments,'command_line'=>$commandLine];
}

function desktop_observation(array $input, int $now,bool $general=false): array
{
    $keys=['observation_id','observed_at','window','process_id','application','left','top','width','height',
        'dpi','browser_origin','sensitive','available','reason','elements','image_png'];
    if($general)$keys=array_merge($keys,['focused_reference','complete']);
    if($general&&array_key_exists('browser_url',$input)){
        $keys[]='browser_url';
        if($input['browser_url']!==null&&(!is_string($input['browser_url'])||strlen($input['browser_url'])>2048
            ||preg_match('/[\x00-\x1f]/',$input['browser_url'])||$input['browser_origin']===null))throw new DesktopRefused('invalid_observation',400);
    }
    if (!desktop_keys($input,$keys) || !desktop_id($input['observation_id'])
        || !is_int($input['observed_at']) || $input['observed_at'] < $now-30 || $input['observed_at'] > $now+5
        || !is_string($input['window']) || preg_match('/\A[1-9][0-9]{0,18}\z/D',$input['window']) !== 1
        || !is_int($input['process_id']) || $input['process_id'] < 1 || !desktop_text($input['application'],80)
        || !is_bool($input['available']) || !is_bool($input['sensitive']) || !is_array($input['elements'])
        || !array_is_list($input['elements']) || count($input['elements']) > 400) throw new DesktopRefused('invalid_observation',400);
    foreach (['left','top','width','height','dpi'] as $field)
        if (!is_int($input[$field])) throw new DesktopRefused('invalid_observation',400);
    if ($input['available']) {
        if ($input['sensitive'] || $input['reason'] !== null || $input['width'] < 32 || $input['width'] > 7680
            || $input['height'] < 32 || $input['height'] > 4320 || $input['dpi'] < 48 || $input['dpi'] > 960
            || abs($input['left']) > 65535 || abs($input['top']) > 65535
            || ($input['browser_origin'] !== null && !($general&&$input['browser_origin']==='browser:blank')
                && ($general?desktop_browser_origin($input['browser_origin']):desktop_origin($input['browser_origin'])) !== $input['browser_origin']))
            throw new DesktopRefused('invalid_observation',400);
    } elseif ($input['image_png'] !== null || $input['elements'] !== [] || !desktop_text($input['reason'],80)) {
        throw new DesktopRefused('invalid_observation',400);
    }
    foreach ($input['elements'] as $element) {
        if (!is_array($element) || !desktop_keys($element,['reference','role','name','password','left','top','width','height'])
            || !desktop_text($element['reference'],16) || !desktop_text($element['role'],100)
            || !desktop_text($element['name'],640,true) || $element['password'] !== false)
            throw new DesktopRefused('invalid_observation',400);
        foreach (['left','top','width','height'] as $field)
            if (!is_int($element[$field]) || abs($element[$field]) > 65535) throw new DesktopRefused('invalid_observation',400);
    }
    if($general&&(!is_bool($input['complete'])||($input['focused_reference']!==null
        &&(!is_string($input['focused_reference'])||!in_array($input['focused_reference'],array_column($input['elements'],'reference'),true)))))
        throw new DesktopRefused('invalid_observation',400);
    if ($input['image_png'] !== null) {
        if (!is_string($input['image_png']) || strlen($input['image_png']) > 2796204) throw new DesktopRefused('invalid_image',400);
        $bytes = base64_decode($input['image_png'],true);
        if ($bytes === false || strlen($bytes) > 2097152 || !str_starts_with($bytes,"\x89PNG\r\n\x1a\n"))
            throw new DesktopRefused('invalid_image',400);
        $info = getimagesizefromstring($bytes);
        if (!$info || $info[0] !== $input['width'] || $info[1] !== $input['height'] || $info[2] !== IMAGETYPE_PNG)
            throw new DesktopRefused('invalid_image',400);
    }
    return $input;
}

function desktop_service_preimage(string $timestamp, string $nonce, string $body): string
{ return MP_DESKTOP_SERVICE_CONTEXT . "\nPOST\n" . MP_DESKTOP_SERVICE_PATH . "\n" . $timestamp . "\n" . $nonce . "\n" . hash('sha256',$body); }
