<?php
declare(strict_types=1);

/** Capture only the production reader, including its bound LIKE pattern and lock clause. */
final class RecipeAllowReadStatement extends PDOStatement
{
    public static ?array $captured=null;
    public function execute(?array $params=null): bool
    {
        if (str_starts_with($this->queryString,'SELECT ') && str_contains($this->queryString,"action='client_recipe_allow'")) {
            self::$captured=[$this->queryString,$params];
        }
        return parent::execute($params);
    }
}

function recipe_fixture_explain_read(PDO $reader,int $client,string $key): array
{
    if (!$reader->inTransaction()) throw new LogicException('Expected a transactional allow read');
    RecipeAllowReadStatement::$captured=null;
    $start=hrtime(true);
    $allowed=westy_recipe_allowed($reader,$client,$key);
    $ms=(hrtime(true)-$start)/1e6;
    $statement=RecipeAllowReadStatement::$captured;
    if (!$statement || !str_ends_with($statement[0],'FOR SHARE')) throw new LogicException('Missing locking allow read');
    [$sql,$params]=$statement;
    $explain=$reader->prepare('EXPLAIN '.$sql);
    $explain->execute($params);
    $plan=$explain->fetchAll(PDO::FETCH_ASSOC);
    $indexed=count($plan)===1 && $plan[0]['key']==='idx_audit_tenant_action_id';
    return compact('allowed','ms','sql','params','plan','indexed');
}
