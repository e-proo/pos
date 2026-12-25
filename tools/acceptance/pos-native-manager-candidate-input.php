<?php

declare(strict_types=1);
require dirname(__DIR__).'/deployment/PosManagerCandidateLab.php';
if(PHP_SAPI!=='cli'||getenv('GITHUB_ACTIONS')!=='true'||PHP_OS_FAMILY!=='Windows'||getenv('GITHUB_REF')!=='refs/heads/pos/development')throw new RuntimeException('Dedicated development-branch disposable Windows runner only.');
/**
 * Exact checkout guard for the later controlled candidate workflow. This
 * script cannot upload an artifact or certify the candidate by itself.
 */
function gitExact(string $root,array $args):string{
    $cmd=array_merge(['git','-C',$root],$args);
    $p=proc_open($cmd,[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if(!is_resource($p))throw new RuntimeException('Cannot inspect exact source checkout.');
    fclose($pipes[0]);$out=stream_get_contents($pipes[1]);fclose($pipes[1]);stream_get_contents($pipes[2]);fclose($pipes[2]);
    if(proc_close($p)!==0||!is_string($out))throw new RuntimeException('Exact source checkout verification failed.');
    return trim($out);
}
try{
    if($argc!==17||!ctype_digit($argv[12])||!ctype_digit($argv[16]))throw new RuntimeException('BASE_FOLDER ROOT ROOT_PIN DOMAIN BASE_CI BASE_OWNER REVIEW_PUBLIC REVIEW_PIN OWNER_PUBLIC OWNER_PIN VERSION SEQUENCE CHECKOUT OUTPUT RUNTIME_JSON SCHEMA');
    $repo=realpath($argv[13]);$out=realpath($argv[14]);$temp=realpath((string)getenv('RUNNER_TEMP'));
    if(!$repo||!$out||!$temp||!str_starts_with(strtolower($out),strtolower($temp).DIRECTORY_SEPARATOR)||is_link($argv[14]))throw new RuntimeException('Candidate workspace must be isolated under hosted runner temp.');
    $sha=(string)getenv('GITHUB_SHA');
    if(!preg_match('/\A[a-f0-9]{40}\z/D',$sha)||gitExact($repo,['rev-parse','HEAD'])!==$sha||gitExact($repo,['status','--porcelain','--untracked-files=all','--','tools/deployment'])!=='')throw new RuntimeException('Candidate source must be the exact unmodified requested commit.');
    foreach(PosManagerRelease::FILES as $name)gitExact($repo,['ls-files','--error-unmatch','--','tools/deployment/'.$name]);
    $epoch=gitExact($repo,['show','-s','--format=%ct','HEAD']);if(!ctype_digit($epoch))throw new RuntimeException('Missing candidate source epoch.');
    $rt=json_decode(PosUpdateTrust::read($argv[15],8192),true,16,JSON_THROW_ON_ERROR);
    if(!is_array($rt))throw new RuntimeException('Missing exact lab runtime configuration.');
    $result=PosManagerCandidateLab::prepare($argv[1],PosUpdateTrust::read($argv[2]),$argv[3],$argv[4],PosUpdateTrust::read($argv[5]),PosUpdateTrust::read($argv[6]),PosUpdateTrust::read($argv[7],8192),$argv[8],PosUpdateTrust::read($argv[9],8192),$argv[10],$sha,$argv[11],(int)$argv[12],$repo.'/tools/deployment',$out,(int)$epoch,$rt,(int)$argv[16],time(),$repo);
    echo PosUpdateTrust::canonical($result).PHP_EOL;
}catch(Throwable $error){fwrite(STDERR,'Native candidate input rejected: '.($error instanceof RuntimeException?$error->getMessage():'invalid candidate input.').PHP_EOL);exit(1);}
