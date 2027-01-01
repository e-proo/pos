// Draft private application release scope, not a signing authority.
// Compare the entire delta from the last independently accepted installed app;
// never classify only the commit that requested a build.
import {execFileSync} from 'node:child_process';
import {createHash} from 'node:crypto';
import {pathToFileURL} from 'node:url';

const SHA=/^[a-f0-9]{40}$/;
const MARKER='tools/acceptance/pos-release-candidate.json';
// Domains are deliberately defined by their actual persistence and user journeys.
// A shared dependency can select multiple domains; a leaf view or language
// change must not silently select unrelated accounting or inventory workflows.
const GROUPS=Object.freeze({
  register:Object.freeze({
    php:['tests/Controllers/SalesControllerTest.php','tests/Models/SaleTest.php','tests/Libraries/SaleTenderPolicyTest.php','tests/Libraries/Sale_libPaymentTest.php','tests/Libraries/SaleSourceCostTest.php','tests/LanguageFilesTest.php'],
    browser:['tools/acceptance/pos-sales-workspace-browser.py','tools/acceptance/pos-sales-mode-browser.py','tools/acceptance/pos-linked-return-browser.py']
  }),
  inventory:Object.freeze({
    php:['tests/Controllers/ItemsControllerTest.php','tests/Controllers/ItemKitsControllerTest.php','tests/Controllers/ReceivingsControllerTest.php','tests/Models/ItemTest.php','tests/Models/ItemSearchTest.php','tests/Models/ItemBulkUpdateTest.php','tests/Models/ItemQuantityTest.php','tests/Models/ItemUnitProfileTest.php','tests/Models/ItemUnitAnchorMigrationTest.php','tests/Models/ReceivingTest.php','tests/Libraries/ItemUnitMathTest.php','tests/Libraries/Barcode_libTest.php','tests/LanguageFilesTest.php'],
    browser:['tools/acceptance/pos-item-units.py','tools/acceptance/pos-purchase-preview-browser.py']
  }),
  item_import:Object.freeze({
    php:['tests/Controllers/ItemsControllerTest.php','tests/Libraries/ItemImportProfileTest.php','tests/Models/ItemUnitProfileTest.php','tests/Libraries/ItemUnitMathTest.php','tests/Models/FxRetailTest.php','tests/LanguageFilesTest.php'],
    browser:['tools/acceptance/pos-item-import-browser.py','tools/acceptance/pos-item-import-custom-browser.py']
  }),
  fx:Object.freeze({
    php:['tests/Models/FxRetailTest.php','tests/Models/PurchaseFxRateTest.php','tests/Models/ItemUnitProfileTest.php','tests/Libraries/ItemUnitMathTest.php','tests/Libraries/FxRetailMathTest.php','tests/Libraries/PurchaseFxTest.php','tests/Libraries/SaleSourceCostTest.php','tests/LanguageFilesTest.php'],
    browser:['tools/acceptance/pos-fx-auto-tracking.py','tools/acceptance/pos-fx-proposal-layout-browser.py','tools/acceptance/pos-package-currency-repricing-browser.py']
  }),
  customer_debts:Object.freeze({
    php:['tests/Controllers/CustomersCsvImportTest.php','tests/Models/CustomerCollectionTest.php','tests/Libraries/ReceivableDueDateTest.php','tests/Models/SaleTest.php','tests/LanguageFilesTest.php'],
    browser:['tools/acceptance/pos-customer-financial-exceptions.py','tools/acceptance/pos-opening-debt-browser.py','tools/acceptance/pos-44-customer-journeys.py']
  }),
  supplier_payables:Object.freeze({
    php:['tests/Models/SupplierPayableTest.php','tests/Controllers/CashupControllerTest.php','tests/Models/PurchaseFxRateTest.php','tests/Libraries/PurchaseFxTest.php','tests/LanguageFilesTest.php'],
    browser:['tools/acceptance/pos-34-payables.py','tools/acceptance/pos-cash-shifts.py']
  }),
  reporting:Object.freeze({
    php:['tests/Controllers/ReportsControllerTest.php','tests/Libraries/ReportWorkspaceTest.php','tests/Models/Reports/Inventory_summaryTest.php','tests/Models/Reports/Inventory_lowTest.php','tests/Models/SaleTest.php','tests/LanguageFilesTest.php'],
    browser:['tools/acceptance/pos-reports-workspace-browser.py','tools/acceptance/pos-inventory-currency-browser.py']
  }),
  shared_ui:Object.freeze({
    php:['tests/Controllers/EmployeesControllerTest.php','tests/Controllers/LoginTest.php','tests/Controllers/NoAccessControllerTest.php','tests/LanguageFilesTest.php'],
    browser:['tools/acceptance/pos-app-header-browser.py','tools/acceptance/pos-form-system-browser.py']
  })
});
const GROUP_STATIC_TESTS=Object.freeze({
  shared_ui:['tools/acceptance/pos-app-header-contract.py'],
  item_import:['tools/acceptance/pos-item-import-workbook.mjs']
});
const R=['register'], I=['inventory'], RI=['register','inventory'], UI=['shared_ui'], IMPORT=['item_import'],
  FX=['fx'], C=['customer_debts'], S=['supplier_payables'], REP=['reporting'];
const itemCore=['register','inventory','item_import','fx'];
const saleCore=['register','inventory','customer_debts','reporting'];
const cashCore=['register','customer_debts','supplier_payables'];
const sourceRules=Object.freeze([
  [/^app\/Helpers\/importfile_helper\.php$/,IMPORT],
  [/^app\/Helpers\/tabular_helper\.php$/,['reporting','shared_ui']],
  [/^app\/Libraries\/ItemImportProfile\.php$/,IMPORT],
  [/^public\/js\/pos-item-import\.js$/,IMPORT],
  [/^app\/Language\/[A-Za-z-]+\/ItemImport\.php$/,IMPORT],
  [/^app\/Controllers\/Sales\.php$/,saleCore],
  [/^app\/Controllers\/Items\.php$/,itemCore],
  [/^app\/Controllers\/Item_kits\.php$/,RI],
  [/^app\/Controllers\/Receivings\.php$/,['inventory','fx','supplier_payables']],
  [/^app\/Models\/(?:Item|ItemUnitProfile)\.php$/,itemCore],
  [/^app\/Models\/Item_quantity\.php$/,RI],
  [/^app\/Models\/Sale\.php$/,saleCore],
  [/^app\/Models\/(?:Receiving|PurchaseCurrencyInvoice)\.php$/,['inventory','fx','supplier_payables']],
  [/^app\/Libraries\/ItemUnitMath\.php$/,itemCore],
  [/^app\/Libraries\/(?:Barcode_lib|Token_lib)\.php$/,RI],
  [/^app\/Libraries\/(?:Sale_lib|SaleTenderPolicy|Linked_sale_return)\.php$/,saleCore],
  [/^app\/Libraries\/SaleSourceCost\.php$/,['register','fx']],
  [/^app\/Libraries\/Receiving_lib\.php$/,['inventory','fx']],
  [/^app\/Models\/FxRetail\.php$/,['fx','reporting']],
  [/^app\/(?:Controllers\/(?:Fx_retail|Purchase_fx)|Libraries\/(?:FxRetailMath|PurchaseFx))\.php$/,FX],
  [/^app\/Models\/PurchaseFxRate\.php$/,['fx','supplier_payables']],
  [/^app\/Controllers\/(?:Customers|Collections|Opening_balances)\.php$/,C],
  [/^app\/Models\/Customer\.php$/,['customer_debts','register']],
  [/^app\/Models\/Customer_(?:activity|collection|collection_followup|opening_balance|receivable|receivable_due_change|rewards)\.php$/,C],
  [/^app\/Libraries\/(?:CollectionFollowupInput|ReceivableDueDate|CustomerActivityReport|CustomerStatement(?:Export|Flat|Print))\.php$/,C],
  [/^app\/Controllers\/(?:Supplier_payables|Suppliers)\.php$/,S],
  [/^app\/Models\/(?:SupplierPayable|Supplier)\.php$/,S],
  [/^app\/(?:Controllers\/(?:Cash_drawers|Cashups)|Models\/(?:CashDrawer|Cashup))\.php$/,cashCore],
  [/^app\/Controllers\/Reports\.php$/,REP],
  [/^app\/Models\/Reports\/[A-Za-z0-9_/-]+\.php$/,REP],
  [/^app\/(?:Controllers\/Purchase_supplier_reports|Models\/PurchaseSupplierReport)\.php$/,['reporting','supplier_payables']],
  [/^app\/Libraries\/ReportWorkspace\.php$/,REP],
  [/^app\/Libraries\/GridDocument\.php$/,['reporting','shared_ui']],
  [/^app\/Views\/sales\/[A-Za-z0-9_/-]+\.php$/,R],
  [/^app\/Views\/items\/form_csv_import\.php$/,IMPORT],
  [/^app\/Views\/items\/(?!form_csv_import\.php$)[A-Za-z0-9_/-]+\.php$/,I],
  [/^app\/Views\/receivings\/(?:supplier_payables|supplier_payable_invoice|supplier_payment_voucher)\.php$/,S],
  [/^app\/Views\/receivings\/(?:fx_retail|fx_retail_nav|purchase_fx|fx_cost_dialog|purchase_inline_cost)\.php$/,FX],
  [/^app\/Views\/receivings\/purchase_supplier_reports\.php$/,['reporting','supplier_payables']],
  [/^app\/Views\/receivings\/(?!(?:supplier_payables|supplier_payable_invoice|supplier_payment_voucher|fx_retail|fx_retail_nav|purchase_fx|fx_cost_dialog|purchase_inline_cost|purchase_supplier_reports)\.php$)[A-Za-z0-9_/-]+\.php$/,I],
  [/^app\/Views\/customers\/[A-Za-z0-9_/-]+\.php$/,C],
  [/^app\/Views\/suppliers\/[A-Za-z0-9_/-]+\.php$/,S],
  [/^app\/Views\/reports\/[A-Za-z0-9_/-]+\.php$/,REP],
  [/^app\/Views\/partial\/(?:pos_app_header|header|pos_modern_navigation|footer)\.php$/,UI],
  [/^app\/Views\/partial\/visibility_js\.php$/,REP],
  [/^app\/Views\/people\/manage\.php$/,['shared_ui','customer_debts']],
  [/^public\/js\/(?:manage_tables|pos-form-system)\.js$/,UI],
  [/^public\/js\/pos-item-units\.js$/,RI],
  [/^public\/js\/pos-(?:sales-workspace|checkout)\.js$/,R],
  [/^public\/js\/pos-supplier-payment\.js$/,S],
  [/^public\/js\/pos-reports-workspace\.js$/,REP],
  [/^public\/css\/pos-(?:app-header|form-adoption|form|modern|rtl|tables|workspace|people|employee-permissions)\.css$/,UI],
  [/^public\/css\/pos-mobile-sales\.css$/,R],
  [/^public\/css\/pos-(?:mobile-customers|customer-statement|opening-balances)\.css$/,C],
  [/^public\/css\/pos-cash-drawers\.css$/,S],
  [/^public\/css\/pos-(?:item-units|modern-stock)\.css$/,I],
  [/^public\/css\/pos-receiving\.css$/,['inventory','fx','supplier_payables']],
  [/^public\/css\/pos-fx-cost-dialog\.css$/,FX],
  [/^public\/css\/pos-supplier-reports\.css$/,['reporting','supplier_payables']],
  [/^public\/css\/pos-(?:reports-workspace|barcode-sheet|print-dialog|print-font|receipt-print|thermal-receipt)\.css$/,REP],
  [/^app\/Language\/[A-Za-z-]+\/(?:ItemUnits|Items|Receivings)\.php$/,I],
  [/^app\/Language\/[A-Za-z-]+\/(?:SalesWorkspace|Sales)\.php$/,R],
  [/^app\/Language\/[A-Za-z-]+\/(?:Customers|OpeningBalances|Collections|ReceivableStatement|CollectionCorrections|AccountPayment)\.php$/,C],
  [/^app\/Language\/[A-Za-z-]+\/(?:FxRetail|PurchaseFx)\.php$/,FX],
  [/^app\/Language\/[A-Za-z-]+\/(?:SupplierPayables|CashDrawers)\.php$/,S],
  [/^app\/Language\/[A-Za-z-]+\/(?:Reports|PurchaseSupplierReports)\.php$/,REP],
  [/^app\/Language\/[A-Za-z-]+\/FormDesign\.php$/,UI]
]);
// No general migration escape hatch: the exact reviewed migration pair
// first anchors pre-existing package prices, then transfers those anchors
// to new side tables and restores the prior published table shapes. Neither
// half alone is approved. A future migration requires a new reviewed policy.
const SCHEMA_MIGRATIONS=Object.freeze({
  'app/Database/Migrations/20270101153000_ItemUnitRelativePrices.php':Object.freeze({
    sha256:'a5ec47c93b8270dcd7020428b6c60e3f447eb39a8098320cde1ac8b3a703e9bb',
    groups:['inventory','fx','register','item_import']
  }),
  'app/Database/Migrations/20270101160700_ItemUnitAnchorTables.php':Object.freeze({
    sha256:'535029d173fe4d716d20e0cfa557637642b1c90d973c1afd8c865234d1aa75d9',
    groups:['inventory','fx','register','item_import']
  })
});
const explicitlyProtected=/^(?:app\/(?:Config|Database|Filters|Commands|Events|Hooks)\/|app\/(?:Controllers|Models|Libraries)\/.*(?:Auth|Security|Employee|Permission|Session|Csrf|TokenStore)|tools\/deployment\/|update-gateway\/|\.github\/|\.agents\/|composer\.(?:json|lock)$|package(?:-lock)?\.json$|gulpfile\.js$|spark$|\.env|public\/(?:index\.php|\.htaccess|resources\/))/i;
const testRules=new Map();
// The first group owning a test is canonical; another domain may reuse it
// without causing a changed test to pull every domain into the plan.
for(const [group,tests] of Object.entries(GROUPS)){
  for(const p of [...tests.php,...tests.browser])if(!testRules.has(p))testRules.set(p,[group]);
}
for(const [group,tests] of Object.entries(GROUP_STATIC_TESTS))for(const path of tests)testRules.set(path,[group]);
// LanguageFilesTest validates all localized keys, not one business domain.
testRules.set('tests/LanguageFilesTest.php',UI);

// Only this separately reviewed publisher/CI tooling overlay may be excluded
// from the initial application delta. No application, runtime, manager, DB,
// auth, dependency or general gateway source is covered by this exception.
const OVERLAY=Object.freeze([
  /^\.github\/workflows\/(?:pos-private-release-route|pos-private-app-candidate|pos-development-focused|phpunit|main|php-linter|pos-windows-deployment|pos-native-windows-integration|pos-update-gateway|build-release)\.yml$/,
  /^tools\/acceptance\/pos-private-(?:app-scope(?:-test)?\.mjs|artifacts(?:-test)?\.mjs|release-route(?:-test)?\.mjs|review-evidence-test\.mjs|review-policy-test\.php|schema-pair-test\.php|signed-review-test\.php|provider-test\.mjs|prior-review-test\.mjs|browser-lab\.sh|extract-artifact\.py|fast-apply\.ps1|fast-fixture\.php|fast-ui\.py)$/,
  /^tools\/deployment\/(?:PosPrivateAppReview\.php|PosPublisherReview\.php|pos-private-app-scope-policy\.json|pos-private-proof-artifact\.php|pos-private-package-artifact\.php|pos-candidate-request\.mjs)$/,
  /^tools\/publisher-v2\/[A-Za-z0-9_.-]+\.(?:ps1|psm1|mjs|txt)$/,
  /^update-gateway\/publisher-private-ci\.mjs$/,
  /^docs\/(?:POS-85-PRIVATE-FAST-RELEASE|POS-95-SCOPED-TESTING)\.md$/
]);

export function exportPrivateScopeContract(){
  return {format:1,policy:'private-app-v1-draft',marker:MARKER,groups:GROUPS,source_rules:sourceRules.map(([re,groups])=>({pattern:re.source,groups})),
    protected_pattern:explicitlyProtected.source,protected_flags:explicitlyProtected.flags,overlay_rules:OVERLAY.map(r=>r.source),static_tests:Object.fromEntries(testRules.entries()),group_static_tests:GROUP_STATIC_TESTS,schema_migrations:SCHEMA_MIGRATIONS};
}
const validPath=p=>typeof p==='string'&&p.length<=500&&!/[\x00-\x1f\x7f\\]/.test(p)&&p.split('/').every(q=>q&&q!=='.'&&q!=='..');
const digest=v=>createHash('sha256').update(JSON.stringify(v)).digest('hex');
const unique=v=>[...new Set(v)].sort();
const groupStaticTests=(selected,changed)=>unique([...selected.flatMap(g=>GROUP_STATIC_TESTS[g]??[]),...changed.filter(p=>p.endsWith('-contract.py')||p.endsWith('.mjs'))]);
const full=(reason,base=null,head=null)=>({format:1,policy:'private-app-v1-draft',profile:'full',base,head,reason,release_authorized:false});
// Only exactReleaseScope supplies the verified migration map. The exported
// path-only classifier intentionally cannot grant a schema profile.
export function classifyApplicationPaths(paths,{base=null,head=null}={}){
  return classify(paths,{base,head},null);
}
function classify(paths,{base,head},verifiedMigrations){
  if(!Array.isArray(paths)||!paths.length||paths.length>500||paths.some(p=>!validPath(p))||new Set(paths).size!==paths.length)return full('Missing or ambiguous path inventory',base,head);
  const groups=new Set(), changedSource=[], changedTests=[], schemaMigrations=[];
  for(const p of paths){
    if(p===MARKER)continue;
    if(Object.hasOwn(SCHEMA_MIGRATIONS,p)){
      const expected=SCHEMA_MIGRATIONS[p];
      if(verifiedMigrations?.get(p)!==expected.sha256)return full('Unverified schema migration: '+p,base,head);
      changedSource.push(p);schemaMigrations.push({path:p,sha256:expected.sha256});
      for(const g of expected.groups)groups.add(g);
      continue;
    }
    if(explicitlyProtected.test(p))return full('Protected input: '+p,base,head);
    if(testRules.has(p)){changedTests.push(p);for(const g of testRules.get(p))groups.add(g);continue;}
    const matching=sourceRules.filter(([pattern])=>pattern.test(p));
    if(matching.length!==1)return full('Unclassified change: '+p,base,head);
    changedSource.push(p);for(const g of matching[0][1])groups.add(g);
  }
  if(!changedSource.length)return full('No application source delta to authorize',base,head);
  if(schemaMigrations.length&&schemaMigrations.length!==Object.keys(SCHEMA_MIGRATIONS).length)
    return full('Incomplete reviewed migration pair',base,head);
  // An application logic/controller change never receives a presentation-only result.
  const logic=changedSource.some(p=>/^app\/(?:Controllers|Models|Libraries|Helpers)\//.test(p)||/^public\/js\//.test(p));
  const selected=unique(groups);
  const cssOnly=changedSource.every(p=>p.endsWith('.css'))&&changedTests.length===0;
  const phpTests=cssOnly?[]:unique(selected.flatMap(g=>GROUPS[g].php));
  const browserTests=unique(selected.flatMap(g=>GROUPS[g].browser));
  const pathInventory=unique(paths);
  return {format:1,policy:'private-app-v1-draft',profile:schemaMigrations.length?'private-app-schema':logic?'private-app-business':'private-app-presentation',base,head,
    path_inventory_sha256:digest(pathInventory),paths:pathInventory,groups:selected,
    ...(schemaMigrations.length?{schema_migrations:schemaMigrations.sort((a,b)=>a.path<b.path?-1:a.path>b.path?1:0)}:{}),
    runtime:{apache:'2.4.72',php:'8.4.29',mariadb:'11.8.9',vc:'14.52.37025.0'},
    database_matrix:[{php:'8.4',database:'mariadb:11.8.9'}],
    php_tests:phpTests,browser_tests:browserTests,static_tests:groupStaticTests(selected,changedTests),changed_tests:unique(changedTests),
    required_jobs:['scope-plan','candidate-build','application-regression','native-fast-update','review-exact-candidate'],
    release_authorized:false};
}
const git=(cwd,...argv)=>execFileSync('git',argv,{cwd,encoding:'buffer',maxBuffer:16*1024*1024,timeout:20000});
const decode=b=>new TextDecoder('utf-8',{fatal:true}).decode(b);
function exactChanges(cwd,from,to){
    const fields=decode(git(cwd,'diff','--raw','-z','--no-renames',from,to,'--')).split('\0');
    if(fields.pop()!==''||fields.length%2)throw Error('Unknown diff framing');
    const changes=[];
    for(let i=0;i<fields.length;i+=2){
      const m=/^:([0-7]{6}) ([0-7]{6}) [a-f0-9]+ [a-f0-9]+ ([AMD])$/.exec(fields[i]);
      if(!m)throw Error('Unknown diff record');
      const [,a,b,status]=m;
      const ordinary=v=>v==='100644'||v==='100755';
      if(!(status==='M'&&a===b&&ordinary(a)||status==='A'&&a==='000000'&&ordinary(b)||status==='D'&&b==='000000'&&ordinary(a)))throw Error('File type or mode changed');
      changes.push({path:fields[i+1],status,b});
    }
    return changes;
}
const exactPaths=(cwd,from,to)=>unique(exactChanges(cwd,from,to).map(c=>c.path));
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
        // A reviewed policy-only ancestor is the original overlay format.
        // A revised policy can instead be pinned at the exact single parent of
        // a marker-only commit. This handles interleaved policy/app history
        // without silently ignoring any changed application paths.
        const priorPolicyPaths=exactPaths(cwd,base,policy);
        let p,v;
        if(priorPolicyPaths.length&&priorPolicyPaths.every(x=>OVERLAY.some(r=>r.test(x)))){
          p=priorPolicyPaths;v=exactPaths(cwd,policy,head);
          if(v.some(x=>p.includes(x)))throw Error('Approved policy overlay changed again');
        }else{
          const parents=decode(git(cwd,'rev-list','--parents','-n','1',head)).trim().split(' ');
          if(parents.length!==2||parents[0]!==head||parents[1]!==policy||
              JSON.stringify(exactPaths(cwd,policy,head))!==JSON.stringify([MARKER]))
            throw Error('Mixed policy overlay requires an exact parent and marker-only candidate commit');
          const raw=exactChanges(cwd,base,head);
          p=unique(raw.filter(c=>OVERLAY.some(r=>r.test(c.path))).map(c=>c.path));
          if(raw.some(c=>p.includes(c.path)&&c.status==='D'))throw Error('Reviewed policy overlay file was deleted');
          v=unique(raw.filter(c=>!p.includes(c.path)).map(c=>c.path));
        }
        if(!p.length||v.some(x=>p.includes(x))||JSON.stringify(unique([...p,...v]))!==JSON.stringify(paths))
          throw Error('Ambiguous policy and application deltas');
        paths=v;overlay={commit:policy,paths:p,path_inventory_sha256:digest(p)};
      }
    }
    if(!paths.includes(MARKER))throw Error('No exact candidate marker change');
    const verifiedMigrations=new Map();
    for(const change of exactChanges(cwd,base,head)){
      if(!paths.includes(change.path)||!Object.hasOwn(SCHEMA_MIGRATIONS,change.path))continue;
      if(change.status!=='A'||change.b!=='100644')throw Error('Reviewed migration must be a new ordinary non-executable file');
      const hash=createHash('sha256').update(git(cwd,'show',head+':'+change.path)).digest('hex');
      if(hash!==SCHEMA_MIGRATIONS[change.path].sha256)throw Error('Reviewed migration content differs');
      verifiedMigrations.set(change.path,hash);
    }
    const result=classify(paths,{base,head},verifiedMigrations);
    return overlay&&result.profile.startsWith('private-app-')?{...result,policy_overlay:overlay}:result;
  }catch(e){return full(e.message,base??null,head??null);}
}
export function exactDevelopmentScope(cwd,before,head){
  try{
    if(!SHA.test(before??'')||!SHA.test(head??'')||before===head)throw Error('Exact distinct development commits required');
    for(const c of [before,head])if(decode(git(cwd,'rev-parse','--verify',c+'^{commit}')).trim()!==c)throw Error('Missing exact commit');
    git(cwd,'merge-base','--is-ancestor',before,head);
    const paths=exactPaths(cwd,before,head);
    if(paths.includes(MARKER))throw Error('Release marker change requires release-specific acceptance');
    const result=classifyApplicationPaths(paths,{base:before,head});
    if(!result.profile.startsWith('private-app-'))return result;
    return {...result,profile:result.profile.replace('private-app-','private-dev-'),required_jobs:[]};
  }catch(e){return full(e.message,before??null,head??null);}
}
if(process.argv[1]&&pathToFileURL(process.argv[1]).href===import.meta.url){
  const [base,head]=process.argv.slice(2);
  console.log(JSON.stringify(exactReleaseScope(process.cwd(),base,head),null,2));
}
