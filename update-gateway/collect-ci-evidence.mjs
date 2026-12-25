// Developer workstation; no publication or signing. The human reviewer
// inspects evidence and signs with a separately pinned offline key.
import {open} from 'node:fs/promises';
import {GitHubEvidenceProvider,collectCandidateEvidence,collectRuntimeCandidateEvidence,collectManagerCandidateEvidence,canonical} from './publisher-ci.mjs';
try {
  if(![5,6].includes(process.argv.length))throw Error('Usage: node collect-ci-evidence.mjs EXACT_COMMIT DOWNLOADED_CANDIDATE_ZIP NEW_EVIDENCE_FILE [RUNTIME_COMPONENT|manager-SEQUENCE]');
  const [, ,commit,archive,output,component]=process.argv;
  const provider=new GitHubEvidenceProvider({token:process.env.POS_GITHUB_READ_TOKEN});
  const manager=component?.match(/^manager-([1-9][0-9]{0,9})$/);
  const evidence=manager?await collectManagerCandidateEvidence(provider,commit,Number(manager[1]),archive):component?await collectRuntimeCandidateEvidence(provider,commit,component,archive):await collectCandidateEvidence(provider,commit,archive);
  const file=await open(output,'wx',0o600);
  try{await file.writeFile(canonical(evidence));await file.sync();}finally{await file.close();}
  process.stdout.write('Verified exact CI candidate evidence; separate owner approval required.\n');
}catch(e){process.stderr.write('CI evidence rejected: '+(e instanceof Error?e.message:'invalid review evidence')+'\n');process.exitCode=1;}
