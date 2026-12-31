/* Integer thousandths for precise user-facing previews. Server revalidates every conversion. */
(function () {
    'use strict';
    const limit = 999999999999999n;
    function normalized(input) {
        return String(input ?? '').trim().replace(/[٠-٩]/g, c => String(c.charCodeAt(0)-0x660))
            .replace(/[۰-۹]/g,c => String(c.charCodeAt(0)-0x6f0)).replace(/٫/g,'.');
    }
    function milli(value, signed=false, whole=false) {
        const s=normalized(value), m=(signed?/^(-?)(\d{1,12})(?:\.(\d{1,3}))?$/:/^()(\d{1,12})(?:\.(\d{1,3}))?$/).exec(s);
        if(!m) throw Error('quantity');
        const v=BigInt(m[2])*1000n+BigInt((m[3]||'').padEnd(3,'0'));
        if(v>limit || (whole && v%1000n!==0n)) throw Error('quantity');
        return m[1]==='-'?-v:v;
    }
    function display(v) {
        const sign=v<0n?'-':''; if(v<0n)v=-v;
        return sign+String(v/1000n)+(v%1000n?'.'+String(v%1000n).padStart(3,'0').replace(/0+$/,''):'');
    }
    function equivalent(v, factor, pack, base) {
        if(!factor || factor<=1000n || (v<0n?-v:v)<factor) return display(v)+' '+base;
        const abs=v<0n?-v:v, rest=abs%factor;
        return (v<0n?'−':'')+String(abs/factor)+' '+pack+(rest?' + '+display(rest)+' '+base:'')+' ('+display(v)+' '+base+')';
    }
    const node=(tag,cls,text)=>{const n=document.createElement(tag);if(cls)n.className=cls;if(text!==undefined)n.textContent=text;return n;};
    function profile(root) {
        const config=JSON.parse(root.dataset.profile), labels=config.labels, details=root.querySelector('[data-unit-details]'),
            base=root.querySelector('[data-unit-base]'), purchase=root.querySelector('[data-unit-purchase]'),
            list=root.querySelector('[data-unit-list]'), payload=root.querySelector('[data-unit-payload]'),
            error=root.querySelector('[data-unit-error]'), empty=root.querySelector('[data-unit-empty]'), add=root.querySelector('[data-unit-add]'),
            legacy=root.closest('form').querySelector('[name=receiving_quantity]');
        let active=config.configured||details.open;
        const field=(label,type,value,attr)=>{
            const wrap=node('label','pos-unit-field'), caption=node('span','',label), input=node('input','form-control');
            input.type='text';input.autocomplete='off';if(type)input.inputMode=type;input.value=value==null?'':(type==='decimal'?String(value).replace(/(\.\d*?)0+$/,'$1').replace(/\.$/,''):value);
            input.setAttribute(attr,'');wrap.append(caption,input);return wrap;
        };
        function choices() {
            const old=purchase.value||config.purchase_key;
            purchase.replaceChildren(new Option(labels[base.value], 'base'));
            list.querySelectorAll('[data-unit-row]').forEach(row=>{
                const label=row.querySelector('[data-unit-label]').value.trim();
                if(label)purchase.add(new Option(label,row.dataset.key));
            });
            purchase.value=Array.from(purchase.options).some(o=>o.value===old)?old:'base';
        }
        function row(data) {
            const wrap=node('section','pos-unit-row');wrap.dataset.unitRow='';wrap.dataset.key=data.unit_key;
            const head=node('div','pos-unit-row-heading'), hint=node('bdi','',data.label||labels.unit_name), remove=node('button','btn btn-link pos-unit-remove',labels.remove);
            remove.type='button';remove.setAttribute('aria-label',labels.remove+' '+(data.label||''));head.append(hint,remove);
            const fields=node('div','pos-unit-row-fields');
            fields.append(field(labels.unit_name,'',data.label,'data-unit-label'),field(labels.factor,'decimal',data.factor,'data-unit-factor'));
            const extra=node('details','pos-unit-optional'), extraSummary=node('summary','',labels.sale_options);
            const extraFields=node('div','pos-unit-row-fields');
            extraFields.append(field(labels.price+' ('+labels.optional+')','decimal',data.sale_price,'data-unit-price'),
                field(labels.barcode+' ('+labels.optional+')','',data.barcode,'data-unit-barcode'));
            if(data.sale_price!=null && data.sale_price!=='')extraSummary.textContent=labels.sale_options+' · '+String(data.sale_price).replace(/(\.\d*?)0+$/,'$1').replace(/\.$/,'');
            extra.append(extraSummary,extraFields);
            wrap.append(head,fields,extra);list.append(wrap);
            remove.addEventListener('click',()=>{wrap.remove();choices();sync();add.focus();});
            wrap.querySelector('[data-unit-label]').addEventListener('input',e=>{hint.textContent=e.target.value||labels.unit_name;choices();});
        }
        function sync() {
            if(!active){payload.value='';return true;}
            if(config.existing_item)root.closest('form').querySelectorAll('input.quantity').forEach(input=>{input.readOnly=true;});
            const units=Array.from(list.querySelectorAll('[data-unit-row]')).map(r=>({
                key:r.dataset.key,label:r.querySelector('[data-unit-label]').value.trim(),
                factor:normalized(r.querySelector('[data-unit-factor]').value),
                sale_price:normalized(r.querySelector('[data-unit-price]').value),
                barcode:r.querySelector('[data-unit-barcode]').value.trim()
            }));
            empty.hidden=units.length>0;add.disabled=units.length>=12;
            let valid=true;
            try {
                units.forEach(u=>{if(!u.label||milli(u.factor,false,base.value==='piece')<=0n)throw Error('unit');});
                if(legacy) {
                    const chosen=units.find(u=>u.key===purchase.value);
                    legacy.value=chosen?chosen.factor:'1';legacy.readOnly=true;
                }
            } catch(e){valid=false;}
            payload.value=JSON.stringify({base_code:base.value,revision:config.revision,purchase_key:purchase.value||'base',units});
            error.hidden=valid;error.textContent=valid?'':labels.invalid_profile;
            return valid;
        }
        config.units.forEach(row);choices();purchase.value=config.purchase_key;
        details.addEventListener('toggle',()=>{if(details.open){active=true;sync();}});
        root.addEventListener('input',()=>sync());
        base.addEventListener('change',()=>{choices();sync();});
        purchase.addEventListener('change',sync);
        add.addEventListener('click',()=>{
            active=true;
            let i=1;const used=new Set(Array.from(list.children).map(r=>r.dataset.key));while(used.has('u'+i))i++;
            row({unit_key:'u'+i,label:'',factor:'',sale_price:'',barcode:''});choices();sync();list.lastElementChild.querySelector('[data-unit-label]').focus();
        });
        root.posValidateProfile=sync;
        root.closest('form').addEventListener('submit',e=>{if(!sync()){e.preventDefault();e.stopImmediatePropagation();details.open=true;}},true);
        sync();
    }
    function count(root) {
        const config=JSON.parse(root.dataset.count),form=root.closest('form'), location=form.querySelector('[name=stock_location]'),
            expected=form.querySelector('[name=expected_quantity]'),actual=form.querySelector('[name=counted_quantity]'),
            payload=form.querySelector('[name=count_units]'),packs=root.querySelector('[data-count-packs]'),
            loose=root.querySelector('[data-count-loose]'),current=root.querySelector('[data-count-current]'),
            total=root.querySelector('[data-count-total]'),delta=root.querySelector('[data-count-delta]'),error=root.querySelector('[data-count-error]');
        const factor=config.pack?milli(config.pack.factor):null;
        function update() {
            try {
                const recorded=milli(expected.value,true);
                current.textContent=equivalent(recorded,factor,config.pack?.label,config.base_label);
                let counted;
                if(packs){
                    if(!packs.value.trim()&&!loose.value.trim())throw Error('quantity');
                    const p=milli(packs.value||'0',false,true),l=milli(loose.value||'0',false,config.whole);
                    counted=p/1000n*factor+l;
                    if(counted>limit)throw Error('quantity');
                    actual.value=display(counted);payload.value=JSON.stringify({key:config.pack.unit_key,factor:config.pack.factor,revision:config.revision,packs:display(p),loose:display(l)});
                }else{counted=milli(actual.value,false,config.whole);payload.value='';}
                total.textContent=display(counted)+' '+config.base_label;
                const d=counted-recorded;
                delta.textContent='\u2066'+(d>0n?'+':'')+display(d).replace('-','−')+'\u2069 '+config.base_label;
                delta.dataset.deltaState=d<0n?'negative':d>0n?'positive':'zero';error.hidden=true;return true;
            }catch(e){total.textContent='—';delta.textContent='—';if(packs){actual.value='';payload.value='';}return false;}
        }
        location.addEventListener('change',()=>{
            expected.value=String(config.quantities[location.value]??'0');
            if(packs){packs.value='';loose.value='';}else actual.value='';
            update();
        });
        root.addEventListener('input',update);
        form.addEventListener('submit',e=>{if(!update()){error.hidden=false;e.preventDefault();e.stopImmediatePropagation();(packs||actual).focus();}},true);
        root.posValidateCount=()=>{const ok=update();error.hidden=ok;if(ok&&!packs)actual.value=display(milli(actual.value,false,config.whole));return ok;};
        update();
    }
    function mountAll(){
        document.querySelectorAll('[data-pos-unit-profile]:not([data-unit-ready])').forEach(root=>{root.dataset.unitReady='1';profile(root);});
        document.querySelectorAll('[data-pos-unit-count]:not([data-unit-ready])').forEach(root=>{root.dataset.unitReady='1';count(root);});
    }
    window.PosItemUnits={mountAll};
    document.addEventListener('DOMContentLoaded',mountAll);
})();
