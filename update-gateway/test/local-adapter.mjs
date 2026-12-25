import {DatabaseSync} from 'node:sqlite';
import {readFileSync} from 'node:fs';
import {sha256} from '../core.mjs';
// Real SQLite executes the exact D1 schema and parameter-bound statements.
export class LocalD1 {
  constructor(path=':memory:',initialize=true){this.db=new DatabaseSync(path);if(initialize)this.db.exec(readFileSync(new URL('../schema.sql',import.meta.url),'utf8'));else this.db.exec('PRAGMA foreign_keys=ON');}
  prepare(sql) {
    const s=this.db.prepare(sql);
    return {bind:(...args)=>({first:async()=>s.get(...args)??null,all:async()=>({results:s.all(...args)}),run:async()=>s.run(...args),execute:()=>s.run(...args)})};
  }
  async batch(statements){this.db.exec('BEGIN IMMEDIATE');try{const r=statements.map(s=>s.execute());this.db.exec('COMMIT');return r;}catch(e){this.db.exec('ROLLBACK');throw e;}}
}
export class LocalR2 {
  #objects=new Map();
  async put(key,bytes,options){
    if(options.onlyIf?.etagDoesNotMatch!=='*')throw Error('conditional create required');
    if(this.#objects.has(key))return null;
    if(await sha256(bytes)!==options.sha256)throw Error('checksum mismatch');
    if(this.#objects.has(key))return null;
    this.#objects.set(key,{bytes:bytes.slice(),sha:options.sha256});return this.head(key);
  }
  async head(key){const o=this.#objects.get(key);if(!o)return null;return {size:o.bytes.length,checksums:{sha256:Uint8Array.from(o.sha.match(/../g),x=>parseInt(x,16)).buffer}};}
  async get(key,{range}={}){const o=this.#objects.get(key);if(!o)return null;const b=range?o.bytes.slice(range.offset,range.offset+range.length):o.bytes;return {...await this.head(key),...(range?{range}:{}),body:new ReadableStream({start(c){c.enqueue(b);c.close();}})};}
  breakObject(key){this.#objects.delete(key);} // TEST-only outage fixture
}
