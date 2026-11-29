<?php
/** Request scope for fixtures that supply their own tenancy functions. */
declare(strict_types=1);

function ai_tenant_context_memo_scope(?callable $run = null): mixed
{
    static $active = null;
    if ($run === null) return $active;
    $previous = $active;
    $active = new ArrayObject();
    try { return $run(); }
    finally { $active = $previous; }
}
