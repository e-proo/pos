// Staging-only R2 transport foundation, separate from the download Worker.
// No bucket creation, public access, overwrite, list, delete or signing.
// The caller must also verify matching D1 policy before administrative use.
import {S3Client,GetObjectCommand,PutObjectCommand,HeadObjectCommand} from '@aws-sdk/client-s3';
import {sha256} from './core.mjs';
import {markerKey,stagingMarker,selectStagingRoute} from './provider-staging.mjs';
const ACCOUNT=/^[a-f0-9]{32}$/,BUCKET=/^pos-staging-[a-z0-9](?:[a-z0-9-]{1,44}[a-z0-9])?$/;
const CREDENTIAL=/^[A-Za-z0-9_-]{16,256}$/;
const KEY=/^sha256\/([a-f0-9]{64})$/;
const BRAND=Symbol('staging-r2');
const PILOT_BRAND=Symbol('private-pilot-r2');
const fail=()=>{throw Error('staging R2 object not confirmed; inspect remote state before retry');};
function checksum(value){
  if(typeof value!=='string'||! /^[A-Za-z0-9+/]{43}=$/.test(value))fail();
  const b=Buffer.from(value,'base64');if(b.length!==32||b.toString('base64')!==value)fail();
  return Uint8Array.from(b).buffer;
}
function exactSize(value){if(!Number.isSafeInteger(value)||value<1||value>1073741824)fail();return value;}
class ProviderR2Transport {
  #client;#bucket;#markers;
  constructor(brand,client,bucket,markers){
    if(![BRAND,PILOT_BRAND].includes(brand)||typeof client?.send!=='function')fail();
    this.#client=client;this.#bucket=bucket;this.#markers=markers;
  }
  async #send(command){return this.#client.send(command,{abortSignal:AbortSignal.timeout(300000)});}
  async get(key){
    // Only binding marker may be read by this admin transport; no arbitrary
    // archive retrieval. Customer file/range streaming remains in the Worker.
    const marker=this.#markers.get(key);if(!marker)fail();
    const digest=await sha256(marker);
    try{
      const r=await this.#send(new GetObjectCommand({Bucket:this.#bucket,Key:key,ChecksumMode:'ENABLED'}));
      const size=exactSize(r.ContentLength),expected=Buffer.byteLength(marker);
      if(size!==expected||Buffer.from(checksum(r.ChecksumSHA256)).toString('hex')!==digest||!r.Body?.[Symbol.asyncIterator]){r.Body?.destroy?.();fail();}
      const chunks=[];let read=0;
      for await(const chunk of r.Body){read+=chunk.length;if(read>expected){r.Body.destroy?.();fail();}chunks.push(Buffer.from(chunk));}
      const bytes=Buffer.concat(chunks);if(read!==size||await sha256(bytes)!==digest||bytes.toString('utf8')!==marker)fail();
      return {size,checksums:{sha256:checksum(r.ChecksumSHA256)},text:async()=>marker};
    }catch{fail();}
  }
  async head(key){
    const match=KEY.exec(key);if(!match)fail();
    try{
      const r=await this.#send(new HeadObjectCommand({Bucket:this.#bucket,Key:key,ChecksumMode:'ENABLED'}));
      const digest=checksum(r.ChecksumSHA256);
      if(Buffer.from(digest).toString('hex')!==match[1])fail();
      return {size:exactSize(r.ContentLength),checksums:{sha256:digest}};
    }catch(e){if(e?.$metadata?.httpStatusCode===404)return null;fail();}
  }
  async put(key,bytes,options){
    const match=KEY.exec(key);
    if(!match||!(bytes instanceof Uint8Array)||options?.onlyIf?.etagDoesNotMatch!=='*'||options.sha256!==match[1]||!exactSize(bytes.byteLength)||await sha256(bytes)!==match[1])fail();
    try{
      const result=await this.#send(new PutObjectCommand({Bucket:this.#bucket,Key:key,Body:bytes,ContentLength:bytes.byteLength,IfNoneMatch:'*',
        ChecksumAlgorithm:'SHA256',ChecksumSHA256:Buffer.from(match[1],'hex').toString('base64'),ContentType:'application/octet-stream'}));
      if(result?.$metadata?.httpStatusCode!==200)fail();
      const verified=await this.head(key);if(verified?.size!==bytes.byteLength)fail();return verified;
    }catch(e){if(e?.$metadata?.httpStatusCode===412)return null;fail();}
  }
  close(){this.#client.destroy?.();}
}

export class ProviderStagingR2 extends ProviderR2Transport {
  static async open({mode,accountId,bucketName,accessKeyId,secretAccessKey,stageId,origin,betaRootPin,routeMode,workersDevAccount,clientFactory=config=>new S3Client(config)}){
    if(mode!=='provider-staging'||!ACCOUNT.test(accountId)||!BUCKET.test(bucketName)||!CREDENTIAL.test(accessKeyId)||!CREDENTIAL.test(secretAccessKey)||typeof clientFactory!=='function')fail();
    try{selectStagingRoute(stageId,origin,routeMode,workersDevAccount);}catch{fail();}
    const marker=stagingMarker({stageId,origin,betaRootPin});
    const config={endpoint:'https://'+accountId+'.r2.cloudflarestorage.com',region:'auto',forcePathStyle:true,followRegionRedirects:false,maxAttempts:1,
      credentials:{accessKeyId,secretAccessKey},requestChecksumCalculation:'WHEN_REQUIRED',responseChecksumValidation:'WHEN_REQUIRED'};
    const candidate=new ProviderStagingR2(BRAND,clientFactory(config),bucketName,new Map([[markerKey(),marker]]));
    try{await candidate.get(markerKey());return candidate;}catch{candidate.close();fail();}
  }
}
export class ProviderPrivatePilotR2 extends ProviderR2Transport {
  static async open({mode,accountId,bucketName,accessKeyId,secretAccessKey,clientFactory=config=>new S3Client(config),...input}){
    if(mode!=='supervised-private-pilot'||!ACCOUNT.test(accountId)||!CREDENTIAL.test(accessKeyId)||!CREDENTIAL.test(secretAccessKey)||typeof clientFactory!=='function')fail();
    const [{stableMarkerKey,stableMarker},{pilotMarkerKey,pilotMarker,privatePilotIdentity}]=await Promise.all([import('./provider-stable-enrollment.mjs'),import('./provider-private-pilot.mjs')]);
    try{privatePilotIdentity(input);if(bucketName!=='pos-stable-enroll-'+input.pilotId.slice(0,16))fail();}catch{fail();}
    const config={endpoint:'https://'+accountId+'.r2.cloudflarestorage.com',region:'auto',forcePathStyle:true,followRegionRedirects:false,maxAttempts:1,
      credentials:{accessKeyId,secretAccessKey},requestChecksumCalculation:'WHEN_REQUIRED',responseChecksumValidation:'WHEN_REQUIRED'};
    const markers=new Map([[stableMarkerKey(),stableMarker(input)],[pilotMarkerKey(),pilotMarker(input)]]);
    const candidate=new ProviderPrivatePilotR2(PILOT_BRAND,clientFactory(config),bucketName,markers);
    try{for(const key of markers.keys())await candidate.get(key);return candidate;}catch{candidate.close();fail();}
  }
}
