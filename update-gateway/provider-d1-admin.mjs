// Staging-only D1 transport foundation. No CLI, no credential discovery,
// no automatic publication, no DDL. Use only from the later isolated admin
// command after explicit provider resource approval; actual provider tests
// are still needed (including batch atomicity and NULL/numeric binding).
import {verifyStagingBindings,selectStagingRoute} from './provider-staging.mjs';
const BRAND=Symbol('staging-d1');
const PILOT_BRAND=Symbol('private-pilot-d1');
const ACCOUNT=/^[a-f0-9]{32}$/;
const DATABASE=/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/;
const TOKEN=/^[A-Za-z0-9_-]{20,256}$/;
const MAX_RESPONSE=8*1024*1024;
const MAX_BATCH=100;
const fail=()=>{throw Error('staging D1 request not confirmed; inspect remote state before retry');};
function validateStatement(sql,params){
  // Only the application code constructs SQL; never expose this object as a
  // generic remote SQL endpoint. Reject transaction control and DDL entirely.
  if(typeof sql!=='string'||sql.length<1||sql.length>64000||!/^\s*(?:SELECT|INSERT|UPDATE|DELETE)\b/i.test(sql)||/;\s*\S/.test(sql)||!Array.isArray(params)||params.length>100)fail();
  for(const x of params)if(x!==null&&!(typeof x==='string'&&x.length<=65536)&&!(typeof x==='number'&&Number.isSafeInteger(x)))fail();
}
async function readResponse(response){
  if(!response.ok||!/^application\/json(?:;|$)/i.test(response.headers.get('content-type')??'')||Number(response.headers.get('content-length')??0)>MAX_RESPONSE||!response.body)fail();
  const reader=response.body.getReader();let total=0;const parts=[];
  try{for(;;){const {done,value}=await reader.read();if(done)break;total+=value.length;if(total>MAX_RESPONSE){await reader.cancel();fail();}parts.push(value);}}finally{reader.releaseLock();}
  const bytes=new Uint8Array(total);let offset=0;for(const p of parts){bytes.set(p,offset);offset+=p.length;}
  try{return JSON.parse(new TextDecoder('utf-8',{fatal:true}).decode(bytes));}catch{fail();}
}
class ProviderD1Transport {
  #url;#token;#fetch;#statements=new WeakMap();
  constructor(brand,{mode,accountId,databaseId,token,fetchImpl=fetch}={}){
    if(!((brand===BRAND&&mode==='provider-staging')||(brand===PILOT_BRAND&&mode==='supervised-private-pilot'))||!ACCOUNT.test(accountId)||!DATABASE.test(databaseId)||!TOKEN.test(token)||typeof fetchImpl!=='function')fail();
    this.#url='https://api.cloudflare.com/client/v4/accounts/'+accountId+'/d1/database/'+databaseId+'/query';
    this.#token=token;this.#fetch=fetchImpl;
  }
  prepare(sql){
    return {bind:(...params)=>{
      validateStatement(sql,params);
      const statement=Object.freeze({
        first:async()=>{const [r]=await this.batch([statement]);return r.results[0]??null;},
        all:async()=>{const [r]=await this.batch([statement]);return r;},
        run:async()=>{const [r]=await this.batch([statement]);return r;}
      });
      this.#statements.set(statement,Object.freeze({sql,params:Object.freeze([...params])}));
      return statement;
    }};
  }
  async batch(statements){
    if(!Array.isArray(statements)||statements.length<1||statements.length>MAX_BATCH)fail();
    const batch=statements.map(s=>{const v=this.#statements.get(s);if(!v)fail();return v;});
    try{
      // Exactly one provider request; never retry a mutation automatically.
      // The response may be lost after commit. Treat any error as uncertain.
      const response=await this.#fetch(this.#url,{method:'POST',redirect:'error',headers:{Authorization:'Bearer '+this.#token,'Content-Type':'application/json',Accept:'application/json'},body:JSON.stringify({batch}),signal:AbortSignal.timeout(30000)});
      const envelope=await readResponse(response);
      if(envelope?.success!==true||!Array.isArray(envelope.errors)||envelope.errors.length!==0||!Array.isArray(envelope.result)||envelope.result.length!==batch.length)fail();
      return envelope.result.map(r=>{
        if(r?.success!==true||!Array.isArray(r.results)||!r.meta||r.meta.served_by_primary!==true||!Number.isSafeInteger(r.meta.changes)||r.meta.changes<0)fail();
        if(r.results.some(x=>!x||typeof x!=='object'||Array.isArray(x)))fail();
        return {results:r.results,meta:{changes:r.meta.changes,served_by_primary:true}};
      });
    }catch{fail();}
  }
}

export class ProviderStagingD1 extends ProviderD1Transport {
  static async open({mode,accountId,databaseId,token,stageId,origin,betaRootPin,routeMode,workersDevAccount,bucket,fetchImpl=fetch}){
    try{selectStagingRoute(stageId,origin,routeMode,workersDevAccount);}catch{fail();}
    const candidate=new ProviderStagingD1(BRAND,{mode,accountId,databaseId,token,fetchImpl});
    try{await verifyStagingBindings({db:candidate,bucket,stageId,origin,betaRootPin});return candidate;}catch{fail();}
  }
}
export class ProviderPrivatePilotD1 extends ProviderD1Transport {
  static async open({mode,accountId,databaseId,token,fetchImpl=fetch,bucket,...input}){
    if(mode!=='supervised-private-pilot')fail();
    const {verifyPrivatePilotBindings,privatePilotIdentity}=await import('./provider-private-pilot.mjs');
    try{privatePilotIdentity(input);}catch{fail();}
    const candidate=new ProviderPrivatePilotD1(PILOT_BRAND,{mode,accountId,databaseId,token,fetchImpl});
    try{await verifyPrivatePilotBindings({db:candidate,bucket,...input});return candidate;}catch{fail();}
  }
}
