<?php
/**
 * Read-only pre-cutover inventory for installed College versions without the
 * authorization/identity migrations. Stream or run server-locally; no app boot,
 * no data mutations, no identifiers or credentials in the result.
 * Usage: php legacy-inventory.php --config=/.../current/bootstrap/cache/config.php --institution=PNMTC
 */
if (PHP_SAPI !== 'cli') exit(1);
$args = getopt('', ['config:','institution:']);
$label = $args['institution'] ?? null;
$path = $args['config'] ?? null;
if (!is_string($label) || !preg_match('/^[A-Za-z0-9 ._-]{1,80}$/D',$label)
    || !is_string($path) || !str_starts_with($path,'/') || !str_ends_with($path,'/bootstrap/cache/config.php') || !is_readable($path)) {
    fwrite(STDERR,"Supply a valid institution label and its absolute cached College configuration path.\n");
    exit(1);
}
try {
    $config = require $path;
    $db = $config['database']['connections'][$config['database']['default']];
    // Do not guess DB URL or TLS options; manual review is required for these.
    if (!in_array($db['driver'],['mysql','mariadb'],true) || !empty($db['url']) || !empty($db['options'])) {
        throw new RuntimeException('Connection requires manual review.');
    }
    $dsn = !empty($db['unix_socket']) ? 'mysql:unix_socket='.$db['unix_socket'] : 'mysql:host='.$db['host'].';port='.$db['port'];
    $pdo = new PDO($dsn.';dbname='.$db['database'].';charset=utf8mb4',$db['username'],$db['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_TIMEOUT=>4]);
    try { $pdo->exec('SET SESSION MAX_EXECUTION_TIME=2000'); }
    catch (Throwable) { $pdo->exec('SET SESSION max_statement_time=2'); }
    $pdo->exec('START TRANSACTION READ ONLY');
    $hasTable = function ($name) use ($pdo) {
        $q=$pdo->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?');$q->execute([$name]);return (bool)$q->fetchColumn();
    };
    $hasColumn = function ($table,$column) use ($pdo) {
        $q=$pdo->prepare('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name=?');$q->execute([$table,$column]);return (bool)$q->fetchColumn();
    };
    foreach (['users','students','model_has_roles','model_has_permissions'] as $table) if (!$hasTable($table)) throw new RuntimeException('Required schema not present.');
    $history=$hasTable('authorization_change_logs');
    $binding=$hasColumn('users','authcentral_user_id') && $hasColumn('users','authcentral_issuer');
    $q=$pdo->prepare("SELECT COUNT(*) total_accounts,
        COALESCE(SUM(r.model_id IS NOT NULL),0) accounts_with_roles,
        COALESCE(SUM(r.model_id IS NULL),0) roleless,
        COALESCE(SUM(p.model_id IS NOT NULL),0) direct_permission_accounts,
        COALESCE(SUM(r.model_id IS NULL AND COALESCE(s.links,0)=0),0) roleless_no_student_link,
        COALESCE(SUM(r.model_id IS NULL AND s.links>1),0) roleless_multiple_links,
        COALESCE(SUM(r.model_id IS NULL AND s.links=1 AND s.active_links=0),0) roleless_inactive_student,
        COALESCE(SUM(r.model_id IS NULL AND s.links=1 AND s.active_links=1 AND (s.email IS NULL OR TRIM(s.email)='' OR LOWER(TRIM(s.email))<>LOWER(TRIM(u.email)))),0) roleless_active_email_mismatch,
        COALESCE(SUM(r.model_id IS NULL AND s.links=1 AND s.active_links=1 AND s.email IS NOT NULL AND TRIM(s.email)<>'' AND LOWER(TRIM(s.email))=LOWER(TRIM(u.email))),0) roleless_active_matching_student
        FROM users u
        LEFT JOIN (SELECT DISTINCT model_id FROM model_has_roles WHERE model_type=?) r ON r.model_id=u.id
        LEFT JOIN (SELECT DISTINCT model_id FROM model_has_permissions WHERE model_type=?) p ON p.model_id=u.id
        LEFT JOIN (SELECT user_id,COUNT(*) links,SUM(LOWER(TRIM(COALESCE(status,'')))='active') active_links,MAX(email) email FROM students WHERE user_id IS NOT NULL GROUP BY user_id) s ON s.user_id=u.id");
    $q->execute(['App\\Models\\User','App\\Models\\User']);
    $result=array_map('intval',$q->fetch(PDO::FETCH_ASSOC));
    $result['authorization_history_available']=$history;
    $result['verified_binding_schema_available']=$binding;
    $result['authentication_mode']=$config['authentication']['method']??'unknown';
    $result['institution']=$label;
    $result['read_only']=true;
    $result['note']='Aggregate only; matching student link is not entitlement proof. No identity matches inferred.';
    if ($binding) $result['locally_bound_accounts']=(int)$pdo->query('SELECT COUNT(*) FROM users WHERE authcentral_user_id IS NOT NULL AND authcentral_issuer IS NOT NULL')->fetchColumn();
    $pdo->exec('ROLLBACK');
    echo json_encode($result,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR),PHP_EOL;
} catch (Throwable $e) {
    if (isset($pdo)) try {$pdo->exec('ROLLBACK');} catch(Throwable) {}
    echo json_encode(['institution'=>$label,'read_only'=>true,'error'=>'Inventory unavailable','error_type'=>get_class($e),'error_code'=>$e->getCode()]),PHP_EOL;
    exit(1);
}
