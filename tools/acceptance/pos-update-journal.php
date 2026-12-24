<?php

declare(strict_types=1);
require dirname(__DIR__) . '/deployment/PosUpdateJournal.php';
$root = sys_get_temp_dir() . '/pos-journal-test-' . bin2hex(random_bytes(10)); mkdir($root,0700);
register_shutdown_function(static function() use ($root): void { $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST); foreach ($files as $entry) { if ($entry->isDir() && !$entry->isLink()) rmdir($entry->getPathname()); else unlink($entry->getPathname()); } rmdir($root); });
$count=0;
function check(bool $ok,string $name): void { global $count; if (!$ok) throw new RuntimeException('FAIL ' . $name); echo 'PASS ' . ++$count . ': ' . $name . PHP_EOL; }
function rejects(callable $fn,string $name): void { try { $fn(); } catch (Throwable) { check(true,$name); return; } check(false,$name); }
function gen(int $i,string $db): array { return ['id' => '1.0.' . $i . '-' . str_repeat(dechex($i),40), 'sequence'=>$i, 'database'=>$db]; }
$original=gen(1,'pos_original'); $next=gen(2,'pos_candidate_2'); $proof=hash('sha256','synthetic service adapter evidence');
rejects(fn()=>PosUpdateJournal::begin($root,$original,gen(2,'pos_original')),'cannot migrate original database');
rejects(fn()=>PosUpdateJournal::begin($root,$original,gen(1,'pos_candidate_1')),'downgrade refused');
$transaction=PosUpdateJournal::begin($root,$original,$next)['transaction'];
check(!PosUpdateJournal::inspect($root,$transaction)['may_reopen'],'prepared transaction cannot reopen traffic');
rejects(fn()=>PosUpdateJournal::begin($root,$original,gen(3,'pos_candidate_3')),'parallel update refused');
rejects(fn()=>PosUpdateJournal::advance($root,$transaction,'candidate_migrated',$proof),'cannot bypass verified backup and restore');
rejects(fn()=>PosUpdateJournal::advance($root,$transaction,'maintenance_closed','missing'),'missing proof refused');
foreach (['maintenance_closed','backup_verified','candidate_restored','candidate_migrated','candidate_healthy','switching'] as $step) {
    PosUpdateJournal::advance($root,$transaction,$step,$proof);
    check(PosUpdateJournal::inspect($root,$transaction)['state']===$step,'durable phase ' . $step);
}
check(str_contains(PosUpdateJournal::inspect($root,$transaction)['recovery_action'],'keep_closed'),'interruption during switch fails closed');
rejects(fn()=>PosUpdateJournal::advance($root,$transaction,'committed',$proof),'cannot commit before final locked verification');
PosUpdateJournal::advance($root,$transaction,'rollback_pending',$proof);
rejects(fn()=>PosUpdateJournal::advance($root,$transaction,'aborted',$proof),'rollback must verify original before reopening');
PosUpdateJournal::advance($root,$transaction,'rolled_back_locked',$proof);
PosUpdateJournal::advance($root,$transaction,'aborted',$proof);
check(PosUpdateJournal::inspect($root,$transaction)['recovery_action']==='resume_verified_original','interrupted update can resume original only after verification');
$success=PosUpdateJournal::begin($root,$original,$next)['transaction'];
foreach (['maintenance_closed','backup_verified','candidate_restored','candidate_migrated','candidate_healthy','switching','switched_locked','committed'] as $step) PosUpdateJournal::advance($root,$success,$step,$proof);
check(PosUpdateJournal::inspect($root,$success)['may_reopen'],'committed verified candidate can open traffic');
rejects(fn()=>PosUpdateJournal::advance($root,$success,'rollback_pending',$proof),'no unsafe old DB restore after commit');
rejects(fn()=>PosUpdateJournal::begin($root,$original,gen(3,'pos_candidate_3')),'cannot update stale generation');
$third=PosUpdateJournal::begin($root,$next,gen(3,'pos_candidate_3'))['transaction'];
check(PosUpdateJournal::inspect($root,$third)['original']===$next,'next update starts from last committed generation');
file_put_contents($root . '/control/' . $third . '/000002.json','{"state":"committed"}');
rejects(fn()=>PosUpdateJournal::inspect($root,$third),'corrupt journal fails closed');
echo "Update journal acceptance: $count checks passed.\n";
