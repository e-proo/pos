#!/usr/bin/env python3
"""Build local print assets from original OFL fonts in a supplied source directory.

Download original sources from google/fonts ofl/{tajawal,ibmplexsansarabic,notosansarabic,cairo}.
Name static files <key>-regular.ttf and <key>-bold.ttf, variable files <key>-variable.ttf,
and each original OFL.txt <key>-OFL.txt. The generated family names intentionally differ
from the originals. Keep Arabic OpenType shaping for browser print and add aliases for
absent Unicode isolated forms consumed by jsPDF's Arabic processor.
"""
import base64, hashlib, io, json, sys, unicodedata
from pathlib import Path
from fontTools import subset
from fontTools.ttLib import TTFont
from fontTools.varLib.instancer import instantiateVariableFont

src=Path(sys.argv[1])
repo=Path(__file__).resolve().parents[2]
families={'tajawal':('POS Print A',None),'ibm-plex':('POS Print B',None),
          'noto-sans':('POS Print C',(400,600)),'cairo':('POS Print D',(400,600))}
ranges='U+0000-024F,U+0590-08FF,U+2000-206F,U+20A0-20CF,U+2212,U+FB1D-FDFF,U+FE70-FEFF,U+FFFD'
manifest={}
for key, (family,weights) in families.items():
    fonts={}
    records={}
    for index,style in enumerate(('normal','bold')):
        suffix='regular' if index==0 else 'bold'
        original=src/(f'{key}-variable.ttf' if weights else f'{key}-{suffix}.ttf')
        f=TTFont(original)
        if weights:
            coords={axis.axisTag:weights[index] if axis.axisTag=='wght' else axis.defaultValue for axis in f['fvar'].axes}
            instantiateVariableFont(f,coords,inplace=True)
        # Missing isolated presentation forms can be mapped to the original base glyph.
        # Connected forms already exist in all four source faces and must not be replaced.
        cmap=f.getBestCmap()
        aliases={}
        for cp in range(0xfe80,0xfefd):
            if cp in cmap: continue
            char=chr(cp)
            dec=unicodedata.normalize('NFKC',char)
            if 'ISOLATED FORM' in unicodedata.name(char,'') and len(dec)==1 and ord(dec) in cmap:
                aliases[cp]=cmap[ord(dec)]
        for table in f['cmap'].tables:
            if table.isUnicode():
                table.cmap.update({k:v for k,v in aliases.items() if k not in table.cmap})
        remaining=[hex(cp) for cp in range(0xfe80,0xfefd) if cp not in f.getBestCmap()]
        if remaining:
            raise ValueError(f'{key}-{style} missing Arabic forms: {remaining}')
        # These are renamed derivatives, not distributed under reserved font names.
        subfamily='Regular' if index==0 else 'Bold'
        psname=family.replace(' ','')+'-'+subfamily
        names={1:family,2:subfamily,3:psname+'-1',4:family+' '+subfamily,6:psname,
               16:family,17:subfamily,18:family+' '+subfamily,21:family,22:subfamily,
               25:family.replace(' ','')}
        for name in list(f['name'].names):
            if name.nameID in names:
                f['name'].setName(names[name.nameID],name.nameID,name.platformID,name.platEncID,name.langID)
        # Preserve shaping features for actual native Arabic print and font previews.
        options=subset.Options()
        options.layout_features=['*']
        options.hinting=False
        options.name_IDs=['*']
        options.name_legacy=True
        options.name_languages=['*']
        sub=subset.Subsetter(options=options)
        sub.populate(unicodes=subset.parse_unicodes(ranges))
        sub.subset(f)
        buf=io.BytesIO()
        f.save(buf)
        fonts[style]=base64.b64encode(buf.getvalue()).decode()
        records[style]={'source_sha256':hashlib.sha256(original.read_bytes()).hexdigest(),
                        'derived_sha256':hashlib.sha256(buf.getvalue()).hexdigest(),
                        'isolated_aliases':len(aliases)}
    output=repo/'public/js/print-fonts'/f'{key}.js'
    output.write_text('/* Generated local OFL font subsets; see public/fonts/pos-print. */\n'
                      'window.posRegisterPrintFont('+json.dumps(key)+', '+json.dumps(fonts,separators=(',',':'))+');\n')
    (repo/'public/fonts/pos-print'/f'{key}-OFL.txt').write_text('\n'.join(line.rstrip() for line in (src/f'{key}-OFL.txt').read_text().splitlines())+'\n')
    manifest[key]=records
(repo/'public/fonts/pos-print/manifest.json').write_text(json.dumps(manifest,indent=2)+'\n')
