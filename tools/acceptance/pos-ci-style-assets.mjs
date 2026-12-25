// Fast static asset smoke for POS-owned CSS; no database, Windows, browser,
// commercial publication or previous-result reuse. Full UI acceptance is separate.
import fs from 'node:fs/promises';
import path from 'node:path';
import {pathToFileURL} from 'node:url';

const managed=/^pos-[a-z0-9-]+\.css$/;
export async function checkStyles(root='public'){
  const publicRoot=await fs.realpath(root), cssRoot=path.join(publicRoot,'css');
  const styles=(await fs.readdir(cssRoot,{withFileTypes:true})).filter(e=>managed.test(e.name));
  if(!styles.length)throw Error('No managed POS styles');
  let references=0;
  for(const entry of styles){
    if(!entry.isFile()||entry.isSymbolicLink())throw Error('Nonregular CSS: '+entry.name);
    const name=path.join(cssRoot,entry.name);
    const css=(await fs.readFile(name,'utf8')).replace(/\/\*[\s\S]*?\*\//g,'');
    // POS-managed styles use direct local files, not dynamic/escaped imports.
    // Deliberately conservative; this is not a general CSS parser or UI test.
    if(/@import\b|\\|https?:|\/\//i.test(css))throw Error('Remote, imported or escaped CSS asset syntax: '+entry.name);
    const candidates=[...css.matchAll(/\burl\s*\(/gi)];
    const matches=[...css.matchAll(/\burl\s*\(\s*(?:"([^"]*)"|'([^']*)'|([^\s"'()]+))\s*\)/gi)];
    if(candidates.length!==matches.length)throw Error('Unsupported URL syntax: '+entry.name);
    for(const m of matches){
      const ref=m[1]??m[2]??m[3];
      if(!ref||/[:\\\x00-\x20?#%]/.test(ref)||ref.startsWith('/'))throw Error('Nonlocal or ambiguous URL: '+entry.name);
      const candidate=path.resolve(cssRoot,ref);
      const relative=path.relative(publicRoot,candidate);
      if(relative==='..'||relative.startsWith('..'+path.sep)||path.isAbsolute(relative))throw Error('URL escapes public root: '+entry.name);
      const target=await fs.realpath(candidate);
      if(target!==candidate||!(await fs.stat(target)).isFile())throw Error('Nonregular local asset: '+entry.name);
      references++;
    }
  }
  return {styles:styles.length,local_references:references,static_only:true,release_authorized:false};
}
if(process.argv[1]&&import.meta.url===pathToFileURL(path.resolve(process.argv[1])).href)console.log(JSON.stringify(await checkStyles()));
