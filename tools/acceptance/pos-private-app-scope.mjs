// Draft private application release scope, not a signing authority.
// Compare the entire delta from the last independently accepted installed app;
// never classify only the commit that requested a build.
import {execFileSync} from 'node:child_process';
import {createHash} from 'node:crypto';
import {pathToFileURL} from 'node:url';

const SHA=/^[a-f0-9]{40}$/;
const MARKER='tools/acceptance/pos-release-candidate.json';
const GROUPS=Object.freeze({
  register:Object.freeze({
    php:['tests/Controllers/SalesControllerTest.php','tests/Controllers/CustomersCsvImportTest.php','tests/Models/SaleTest.php','tests/Models/CustomerCollectionTest.php','tests/Libraries/SaleTenderPolicyTest.php','tests/Libraries/Sale_libPaymentTest.php','tests/Libraries/SaleSourceCostTest.php'],
    browser:['tools/acceptance/pos-sales-workspace-browser.py','tools/acceptance/pos-sales-mode-browser.py','tools/acceptance/pos-linked-return-browser.py','tools/acceptance/pos-customer-financial-exceptions.py']
  }),
  inventory:Object.freeze({
    php:['tests/Controllers/ItemsControllerTest.php','tests/Controllers/ItemKitsControllerTest.php','tests/Controllers/ReceivingsControllerTest.php','tests/Models/ItemTest.php','tests/Models/ItemSearchTest.php','tests/Models/ItemBulkUpdateTest.php','tests/Models/ItemQuantityTest.php','tests/Models/ItemUnitProfileTest.php','tests/Models/ReceivingTest.php','tests/Models/FxRetailTest.php','tests/Models/SupplierPayableTest.php','tests/Libraries/ItemUnitMathTest.php','tests/Libraries/PurchaseFxTest.php','tests/Libraries/Barcode_libTest.php'],
    browser:['tools/acceptance/pos-item-units.py','tools/acceptance/pos-purchase-preview-browser.py']
  }),
  shared_ui:Object.freeze({
    php:['tests/Controllers/EmployeesControllerTest.php','tests/Controllers/LoginTest.php','tests/Controllers/SalesControllerTest.php','tests/Controllers/ItemsControllerTest.php','tests/Controllers/NoAccessControllerTest.php','tests/LanguageFilesTest.php'],
    browser:['tools/acceptance/pos-app-header-browser.py','tools/acceptance/pos-form-system-browser.py']
  }),
  item_import:Object.freeze({
    php:['tests/Controllers/ItemsControllerTest.php','tests/Libraries/ItemImportProfileTest.php','tests/Models/ItemUnitProfileTest.php','tests/Libraries/ItemUnitMathTest.php','tests/Models/FxRetailTest.php','tests/LanguageFilesTest.php'],
    browser:['tools/acceptance/pos-item-import-browser.py','tools/acceptance/pos-item-import-custom-browser.py']
  }),
  reporting:Object.freeze({
    php:['tests/Controllers/ReportsControllerTest.php','tests/Libraries/ReportWorkspaceTest.php','tests/Models/SaleTest.php'],
    browser:['tools/acceptance/pos-reports-workspace-browser.py']
  })
});
const R=['register'], I=['inventory'], RI=['register','inventory'], UI=['shared_ui'];
const sourceRules=Object.freeze([
  [/^app\/Helpers\/importfile_helper\.php$/,['item_import']],
  [/^app\/Libraries\/ItemImportProfile\.php$/,['item_import']],
  [/^public\/js\/pos-item-import\.js$/,['item_import']],
  [/^app\/Language\/[A-Za-z-]+\/ItemImport\.php$/,['item_import']],
  [/^app\/Controllers\/Sales\.php$/,RI],
  [/^app\/Controllers\/(?:Items|Item_kits|Receivings)\.php$/,RI],
  [/^app\/Models\/(?:Item|ItemUnitProfile|Item_quantity|Sale|Receiving)\.php$/,RI],
  [/^app\/Libraries\/(?:ItemUnitMath|SaleSourceCost|Token_lib|Barcode_lib|Sale_lib|Receiving_lib)\.php$/,RI],
  [/^app\/Views\/sales\/[A-Za-z0-9_/-]+\.php$/,R],
  [/^app\/Views\/items\/form_csv_import\.php$/,['item_import']],
  [/^app\/Views\/(?:items\/(?!form_csv_import\.php$)|receivings\/)[A-Za-z0-9_/-]+\.php$/,I],
  [/^app\/Views\/customers\/[A-Za-z0-9_/-]+\.php$/,R],
  [/^app\/Views\/reports\/[A-Za-z0-9_/-]+\.php$/,['reporting']],
  [/^app\/Views\/partial\/(?:pos_app_header|header|pos_modern_navigation|footer)\.php$/,UI],
  [/^public\/js\/(?:manage_tables|pos-form-system)\.js$/,UI],
  [/^public\/js\/pos-item-units\.js$/,RI],
  [/^public\/js\/pos-(?:sales-workspace|checkout)\.js$/,R],
  [/^public\/css\/pos-(?:app-header|form-adoption|form|modern|rtl|tables|workspace|people|employee-permissions)\.css$/,UI],
  [/^public\/css\/pos-(?:mobile-sales|cash-drawers|mobile-customers|customer-statement)\.css$/,R],
  [/^public\/css\/pos-(?:item-units|modern-stock|receiving|fx-cost-dialog|supplier-reports)\.css$/,I],
  [/^public\/css\/pos-(?:reports-workspace|barcode-sheet|print-dialog|print-font|receipt-print|thermal-receipt)\.css$/,['reporting']],
  [/^app\/Language\/(?:ar-EG|ar-LB|en)\/(?:ItemUnits|SalesWorkspace|Items|Sales|Customers|Receivings|FormDesign|Reports)\.php$/,UI]
]);
const explicitlyProtected=/^(?:app\/(?:Config|Database|Filters|Commands|Events|Hooks)\/|app\/(?:Controllers|Models|Libraries)\/.*(?:Auth|Security|Employee|Permission|Session|Csrf|TokenStore)|tools\/deployment\/|update-gateway\/|\.github\/|\.agents\/|composer\.(?:json|lock)$|package(?:-lock)?\.json$|gulpfile\.js$|spark$|\.env|public\/(?:index\.php|\.htaccess|resources\/))/i;
const testRules=new Map();
for(const [group,tests] of Object.entries(GROUPS)){
  for(const p of [...tests.php,...tests.browser])testRules.set(p,[...new Set([...(testRules.get(p)??[]),group])]);
}
testRules.set('tools/acceptance/pos-app-header-contract.py',UI);
testRules.set('tools/acceptance/pos-item-import-workbook.mjs',['item_import']);

// Only this separately reviewed publisher/CI tooling overlay may be excluded
// from the initial application delta. No application, runtime, manager, DB,
// auth, dependency or general gateway source is covered by this exception.
const OVERLAY=Object.freeze([
  /^\.github\/workflows\/(?:pos-private-release-route|pos-private-app-candidate|phpunit|main|php-linter|pos-windows-deployment|pos-native-windows-integration|pos-update-gateway|build-release)\.yml$/,
  /^tools\/acceptance\/pos-private-(?:app-scope(?:-test)?\.mjs|artifacts(?:-test)?\.mjs|release-route(?:-test)?\.mjs|review-evidence-test\.mjs|review-policy-test\.php|signed-review-test\.php|provider-test\.mjs|prior-review-test\.mjs|browser-lab\.sh|extract-artifact\.py|fast-apply\.ps1|fast-fixture\.php|fast-ui\.py)$/,
  /^tools\/deployment\/(?:PosPrivateAppReview\.php|PosPublisherReview\.php|pos-private-app-scope-policy\.json|pos-private-proof-artifact\.php|pos-private-package-artifact\.php|pos-candidate-request\.mjs)$/,
  /^tools\/publisher-v2\/[A-Za-z0-9_.-]+\.(?:ps1|psm1|mjs|txt)$/,
  /^update-gateway\/publisher-private-ci\.mjs$/,
  /^docs\/POS-85-PRIVATE-FAST-RELEASE\.md$/
]);

export function exportPrivateScopeContract(){
  return {format:1,policy:'private-app-v1-draft',marker:MARKER,groups:GROUPS,source_rules:sourceRules.map(([re,groups])=>({pattern:re.source,groups})),
    protected_pattern:explicitlyProtected.source,protected_flags:explicitlyProtected.flags,overlay_rules:OVERLAY.map(r=>r.source),static_tests:Object.fromEntries(testRules.entries())};
}
const validPath=p=>typeof p==='string'&&p.length<=500&&!/[\x00-\x1f\x7f\\]/.test(p)&&p.split('/').every(q=>q&&q!=='.'&&q!=='..');
const digest=v=>createHash('sha256').update(JSON.stringify(v)).digest('hex');
const unique=v=>[...new Set(v)].sort();
const groupStaticTests=(selected,changed)=>unique([...(selected.includes('shared_ui')?['tools/acceptance/pos-app-header-contract.py']:[]),...(selected.includes('item_import')?['tools/acceptance/pos-item-import-workbook.mjs']:[]),...changed.filter(p=>p.endsWith('-contract.py'))]);
const full=(reason,base=null,head=null)=>({format:1,policy:'private-app-v1-draft',profile:'full',base,head,reason,release_authorized:false});
export function classifyApplicationPaths(paths,{base=null,head=null}={}){
  if(!Array.isArray(paths)||!paths.length||paths.length>500||paths.some(p=>!validPath(p))||new Set(paths).size!==paths.length)return full('Missing or ambiguous path inventory',base,head);
  const groups=new Set(), changedSource=[], changedTests=[];
  for(const p of paths){
    if(p===MARKER)continue;
    if(explicitlyProtected.test(p))return full('Protected input: '+p,base,head);
    if(testRules.has(p)){changedTests.push(p);for(const g of testRules.get(p))groups.add(g);continue;}
    const matching=sourceRules.filter(([pattern])=>pattern.test(p));
    if(matching.length!==1)return full('Unclassified change: '+p,base,head);
    changedSource.push(p);for(const g of matching[0][1])groups.add(g);
  }
  if(!changedSource.length)return full('No application source delta to authorize',base,head);
  // An application logic/controller change never receives a presentation-only result.
  const logic=changedSource.some(p=>/^app\/(?:Controllers|Models|Libraries)\//.test(p)||/^public\/js\//.test(p));
  if(logic)for(const g of ['register','inventory','shared_ui'])groups.add(g);
  const selected=unique(groups);
  const cssOnly=changedSource.every(p=>p.endsWith('.css'))&&changedTests.length===0;
  const phpTests=cssOnly?[]:unique(selected.flatMap(g=>GROUPS[g].php));
  const browserTests=unique(selected.flatMap(g=>GROUPS[g].browser));
  const pathInventory=unique(paths);
  return {format:1,policy:'private-app-v1-draft',profile:logic?'private-app-business':'private-app-presentation',base,head,
    path_inventory_sha256:digest(pathInventory),paths:pathInventory,groups:selected,
    runtime:{apache:'2.4.72',php:'8.4.29',mariadb:'11.8.9',vc:'14.52.37025.0'},
    database_matrix:[{php:'8.4',database:'mariadb:11.8.9'}],
    php_tests:phpTests,browser_tests:browserTests,static_tests:groupStaticTests(selected,changedTests),changed_tests:unique(changedTests),
    required_jobs:['scope-plan','candidate-build','application-regression','native-fast-update','review-exact-candidate'],
    release_authorized:false};
}
const git=(cwd,...argv)=>execFileSync('git',argv,{cwd,encoding:'buffer',maxBuffer:16*1024*1024,timeout:20000});
const decode=b=>new TextDecoder('utf-8',{fatal:true}).decode(b);
function exactPaths(cwd,from,to){
    const fields=decode(git(cwd,'diff','--raw','-z','--no-renames',from,to,'--')).split('\0');
    if(fields.pop()!==''||fields.length%2)throw Error('Unknown diff framing');
    const paths=[];
    for(let i=0;i<fields.length;i+=2){
      const m=/^:([0-7]{6}) ([0-7]{6}) [a-f0-9]+ [a-f0-9]+ ([AMD])$/.exec(fields[i]);
      if(!m)throw Error('Unknown diff record');
      const [,a,b,status]=m;
      const ordinary=v=>v==='100644'||v==='100755';
      if(!(status==='M'&&a===b&&ordinary(a)||status==='A'&&a==='000000'&&ordinary(b)||status==='D'&&b==='000000'&&ordinary(a)))throw Error('File type or mode changed');
      paths.push(fields[i+1]);
    }
    return unique(paths);
}
export function exactReleaseScope(cwd,base,head){
  try{
    if(!SHA.test(base??'')||!SHA.test(head??'')||base===head)throw Error('Exact distinct source commits required');
    for(const c of [base,head])if(decode(git(cwd,'rev-parse','--verify',c+'^{commit}')).trim()!==c)throw Error('Missing exact commit');
    git(cwd,'merge-base','--is-ancestor',base,head);
    const readMarker=c=>JSON.parse(decode(git(cwd,'show',c+':'+MARKER)));
    const old=readMarker(base), next=readMarker(head);
    const markerValid=m=>m&&(
      m.format===1&&Object.keys(m).sort().join(',')==='format,nonce,sequence,version'||
      m.format===2&&['base_artifact_sha256,base_commit,format,nonce,sequence,version','base_artifact_sha256,base_commit,format,nonce,policy_commit,sequence,version'].includes(Object.keys(m).sort().join(','))&&(!('policy_commit' in m)||SHA.test(m.policy_commit??''))&&SHA.test(m.base_commit??'')&&/^[a-f0-9]{64}$/.test(m.base_artifact_sha256??'')
    )&&typeof m.version==='string'&&/^\d+\.\d+\.\d+(?:-[a-z0-9.-]+)?$/.test(m.version)&&Number.isSafeInteger(m.sequence)&&m.sequence>=1&&/^[a-f0-9]{32}$/.test(m.nonce);
    if(!markerValid(old)||!markerValid(next)||(next.format===2&&next.base_commit!==base)||next.sequence!==old.sequence+1||old.nonce===next.nonce)throw Error('Candidate must advance the prior application exactly once');
    let paths=exactPaths(cwd,base,head),overlay=null;
    if(next.format===2&&next.policy_commit){
      const policy=next.policy_commit;
      if(decode(git(cwd,'rev-parse','--verify',policy+'^{commit}')).trim()!==policy)throw Error('Unknown reviewed policy commit');
      git(cwd,'merge-base','--is-ancestor',policy,head);
      let alreadyInBase=false;try{git(cwd,'merge-base','--is-ancestor',policy,base);alreadyInBase=true}catch{}
      if(!alreadyInBase){
        git(cwd,'merge-base','--is-ancestor',base,policy);
        const p=exactPaths(cwd,base,policy);
        if(!p.length||p.some(x=>!OVERLAY.some(r=>r.test(x))))throw Error('Initial policy delta contains non-reviewed tooling');
        const v=exactPaths(cwd,policy,head);
        if(v.some(x=>p.includes(x)))throw Error('Approved policy overlay changed again');
        if(JSON.stringify(unique([...p,...v]))!==JSON.stringify(paths))throw Error('Ambiguous policy and application deltas');
        paths=v;overlay={commit:policy,paths:p,path_inventory_sha256:digest(p)};
      }
    }
    if(!paths.includes(MARKER))throw Error('No exact candidate marker change');
    const result=classifyApplicationPaths(paths,{base,head});
    return overlay&&result.profile.startsWith('private-app-')?{...result,policy_overlay:overlay}:result;
  }catch(e){return full(e.message,base??null,head??null);}
}
if(process.argv[1]&&pathToFileURL(process.argv[1]).href===import.meta.url){
  const [base,head]=process.argv.slice(2);
  console.log(JSON.stringify(exactReleaseScope(process.cwd(),base,head),null,2));
}
