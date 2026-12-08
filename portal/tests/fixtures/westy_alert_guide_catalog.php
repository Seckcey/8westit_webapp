<?php
declare(strict_types=1);

/** Rehash a disposable staff index. Keep its article schema and manifest identical to the release. */
function guide_fixture_catalog(array $articles, bool $badHash = false): void
{
    static $root;
    if ($root === null) {
        $root = sys_get_temp_dir().'/mp-alert-guides-'.bin2hex(random_bytes(8));
        if (!mkdir($root.'/staff', 0700, true)) throw new RuntimeException('Could not create guide fixture');
        register_shutdown_function(static function () use ($root): void {
            foreach (['staff-index.json','help-manifest.json'] as $name) unlink($root.'/staff/'.$name);
            rmdir($root.'/staff');
            rmdir($root);
        });
    }
    $version = '0.4.5';
    $bytes = json_encode(['format'=>'8west-help-index-v1','index'=>'staff','version'=>$version,'articles'=>$articles],
        JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)."\n";
    file_put_contents($root.'/staff/staff-index.json', $bytes);
    file_put_contents($root.'/staff/help-manifest.json', json_encode([
        'format'=>'8west-help-manifest-v1','index'=>'staff','version'=>$version,
        'files'=>['staff-index.json'=>['sha256'=>$badHash ? str_repeat('0',64) : hash('sha256',$bytes),'bytes'=>strlen($bytes)]],
        'hash_format'=>'SHA-256 of the exact LF file bytes',
    ], JSON_THROW_ON_ERROR)."\n");
    help_catalog_use_dir($root);
}

function guide_fixture_article(string $id, string $text = 'Reviewed fixture.'): array
{
    return ['id'=>$id,'anchor'=>$id,'app'=>'milepost','audience'=>['technician','msp_admin'],'title'=>'Fixture guide',
        'summary'=>'Fixture summary.','keywords'=>[],'ui_labels'=>[],'related'=>[],'audience_label'=>null,
        'application'=>null,'order'=>0,'legacy_guide'=>false,'last_verified'=>['date'=>'2026-01-01','commit'=>'aaaaaaa'],
        'body'=>['format'=>'text','text'=>$text],'approval'=>['approved_by'=>'fable-5.2','verdict'=>'Reviewed fixture']];
}
