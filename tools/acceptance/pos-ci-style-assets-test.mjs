import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import os from 'node:os';
import path from 'node:path';
import {checkStyles} from './pos-ci-style-assets.mjs';

test('managed CSS local asset check rejects remote, missing, escape, import and ambiguous URL',async()=>{
 const root=await fs.mkdtemp(path.join(os.tmpdir(),'pos-style-'));
 try{
  await fs.mkdir(path.join(root,'css'));await fs.mkdir(path.join(root,'fonts'));
  await fs.writeFile(path.join(root,'fonts','local.woff'),'fixture');
  const css=path.join(root,'css','pos-fixture.css');
  async function write(value){await fs.writeFile(css,value);}
  await write('.a{src:url("../fonts/local.woff")} /* url(https://ignored.invalid) */');
  assert.deepEqual(await checkStyles(root),{styles:1,local_references:1,static_only:true,release_authorized:false});
  for(const value of ['.a{src:url(https://example.invalid/font)}','.a{src:url(//example.invalid/font)}','.a{src:url("../fonts/missing.woff")}','.a{src:url("../../outside.woff")}','@import "https://example.invalid/a.css";','.a{src:url(var(--font))}', '.a{background:image-set("https://example.invalid/a.png" 1x)}','.a{src:url("\\66 ont")}']){
   await write(value);await assert.rejects(checkStyles(root));
  }
 }finally{await fs.rm(root,{recursive:true,force:true});}
});
