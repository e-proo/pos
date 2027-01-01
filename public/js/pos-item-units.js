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
            newPreset=root.querySelector('[data-unit-new-preset]'), legacy=root.closest('form').querySelector('[name=receiving_quantity]');
        let active=config.configured;
        const field=(label,type,value,attr)=>{
            const wrap=node('label','pos-unit-field '+(type==='decimal'?'pos-field-compact':'pos-field-normal')), caption=node('span','',label), input=node('input','form-control');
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
        // Generic package sizes belong to the individual item; only physical
        // conversions and a dozen have a fixed mathematical factor.
        const packagePresets = ['carton', 'box', 'bag', 'bundle', 'pack'];
        const measuredPresets = {
            piece: {dozen: '12'},
            kg: {gram: '0.001'},
            litre: {millilitre: '0.001'},
            metre: {centimetre: '0.01', millimetre: '0.001'}
        };
        function populatePresets(select) {
            const selected = select.value;
            select.replaceChildren(new Option(labels.preset_custom, 'custom'));
            packagePresets.forEach(key => select.add(new Option(labels['preset_'+key], key)));
            Object.keys(measuredPresets[base.value] || {}).forEach(key => select.add(new Option(labels['preset_'+key], key)));
            const valid = Array.from(select.options).some(option => option.value === selected);
            select.value = valid ? selected : 'custom';
            if (!valid) select.dispatchEvent(new Event('change'));
        }
        function row(data, selectedPreset='custom') {
            const wrap=node('section','pos-unit-row');wrap.dataset.unitRow='';wrap.dataset.key=data.unit_key;
            const head=node('div','pos-unit-row-heading'), hint=node('bdi','',data.label||labels.unit_name), remove=node('button','btn btn-link pos-unit-remove',labels.remove);
            remove.type='button';remove.setAttribute('aria-label',labels.remove+' '+(data.label||''));head.append(hint,remove);
            const fields=node('div','pos-unit-row-fields');
            const presetField=node('label','pos-unit-field pos-unit-preset pos-field-normal'), preset=node('select','form-control');
            preset.setAttribute('data-unit-preset','');
            presetField.append(node('span','',labels.preset),preset);
            // Existing historical/custom labels are retained verbatim. Presets
            // are merely an explicit shortcut for entering a new/edited unit.
            populatePresets(preset);
            fields.append(presetField,field(labels.unit_name,'',data.label,'data-unit-label'),field(labels.factor,'decimal',data.factor,'data-unit-factor'));
            const extra=node('details','pos-unit-optional'), extraSummary=node('summary','',labels.sale_options);
            const extraFields=node('div','pos-unit-row-fields');
            extraFields.append(field(labels.price+' ('+labels.optional+')','decimal',data.sale_price,'data-unit-price'),
                field(labels.barcode+' ('+labels.optional+')','',data.barcode,'data-unit-barcode'));
            if(data.sale_price!=null && data.sale_price!=='')extraSummary.textContent=labels.sale_options+' · '+String(data.sale_price).replace(/(\.\d*?)0+$/,'$1').replace(/\.$/,'');
            extra.append(extraSummary,extraFields);
            wrap.append(head,fields,extra);list.append(wrap);
            remove.addEventListener('click',()=>{active=true;wrap.remove();choices();sync();add.focus();});
            const unitLabel=wrap.querySelector('[data-unit-label]'), factor=wrap.querySelector('[data-unit-factor]'),
                priceField=wrap.querySelector('[data-unit-price]');
            wrap.dataset.priceOriginal=normalized(priceField.value);wrap.dataset.factorOriginal=normalized(factor.value);
            const priceHint=node('small','pos-unit-help');
            priceField.closest('label').append(priceHint);
            const basePrice=root.closest('form').querySelector('[name=unit_price]');
            const cents=value=>{
                const m=/^(\d{1,13})(?:\.(\d{1,2}))?$/.exec(normalized(value).replace(/[,٬]/g,''));
                if(!m)throw Error('price');
                return BigInt(m[1])*100n+BigInt((m[2]||'').padEnd(2,'0'));
            };
            const money=value=>String(value/100n)+(value%100n?'.'+String(value%100n).padStart(2,'0'):'');
            function pricePreview(){
                priceHint.textContent='';extraSummary.textContent=labels.sale_options;
                try {
                    const baseCents=cents(basePrice.value), f=milli(factor.value), raw=normalized(priceField.value);
                    if(f<=0n)return;
                    const total=baseCents*f;
                    if(raw===''){
                        priceHint.textContent=labels.price_auto.replace('{price}',money((total+500n)/1000n));
                        extraSummary.textContent=labels.sale_options+' · '+priceHint.textContent;return;
                    }
                    let custom=cents(raw), anchor=baseCents;
                    if(raw===wrap.dataset.priceOriginal && normalized(factor.value)===wrap.dataset.factorOriginal && data.sale_price_base){
                        custom=cents(data.anchor_price);anchor=cents(data.sale_price_base);
                    }
                    const full=anchor*f;
                    if(full===0n){priceHint.textContent=labels.price_zero_base;return;}
                    const difference=full-custom*1000n;
                    const scaled=((difference<0n?-difference:difference)*10000n+full/2n)/full;
                    const effective=(baseCents*custom+anchor/2n)/anchor;
                    priceHint.textContent=(difference<0n?labels.price_surcharge:labels.price_discount)
                        .replace('{percent}',money(scaled)).replace('{price}',money(effective));
                    extraSummary.textContent=labels.sale_options+' · '+priceHint.textContent;
                }catch(e){}
            }
            priceField.addEventListener('input',pricePreview);factor.addEventListener('input',pricePreview);
            if(basePrice)basePrice.addEventListener('input',pricePreview);
            pricePreview();
            let autoLabel=false;
            const factorCaption=factor.closest('label').querySelector('span');
            factor.placeholder=labels.factor_example;
            const updateHint=()=>{
                hint.textContent=unitLabel.value||labels.unit_name;
                const selected=preset.value==='custom'?unitLabel.value.trim():labels['preset_'+preset.value];
                factorCaption.textContent=selected
                    ? labels.factor_prompt.replace('{base}',labels[base.value]).replace('{unit}',selected)
                    : labels.factor;
                choices();
            };
            unitLabel.addEventListener('input',()=>{autoLabel=false;updateHint();});
            factor.addEventListener('input',()=>{
                if(autoLabel && packagePresets.includes(preset.value)){
                    const value=normalized(factor.value);
                    unitLabel.value=labels['preset_'+preset.value]+(value?' '+value:'');
                    updateHint();
                }
            });
            preset.addEventListener('change',()=>{
                active=true;
                const key=preset.value;
                if(key==='custom'){
                    autoLabel=false;factor.readOnly=false;updateHint();sync();return;
                }
                const fixed=(measuredPresets[base.value]||{})[key];
                autoLabel=true;
                unitLabel.value=labels['preset_'+key];
                factor.value=fixed??'';
                factor.readOnly=fixed!==undefined;
                updateHint();pricePreview();sync();
                if(fixed===undefined)factor.focus();
            });
            // The displayed conversion question also follows a change in the
            // base unit before this configuration is saved.
            wrap.posUpdateUnitHint=updateHint;
            updateHint();
            if(selectedPreset!=='custom') { preset.value=selectedPreset; preset.dispatchEvent(new Event('change')); }
            else if(!data.label && active) unitLabel.focus();
        }
        function sync() {
            const units=Array.from(list.querySelectorAll('[data-unit-row]')).map(r=>({
                key:r.dataset.key,label:r.querySelector('[data-unit-label]').value.trim(),
                factor:normalized(r.querySelector('[data-unit-factor]').value),
                sale_price:normalized(r.querySelector('[data-unit-price]').value),
                price_unchanged:r.dataset.priceOriginal===normalized(r.querySelector('[data-unit-price]').value) && r.dataset.factorOriginal===normalized(r.querySelector('[data-unit-factor]').value),
                barcode:r.querySelector('[data-unit-barcode]').value.trim()
            }));
            empty.hidden=units.length>0;add.disabled=newPreset.disabled=units.length>=12;
            if(!active){payload.value='';return true;}
            if(config.existing_item) root.closest('form').querySelectorAll('input.quantity').forEach(input=>{input.readOnly=true;});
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
        populatePresets(newPreset);newPreset.value='carton';
        config.units.forEach(u=>row(u));choices();purchase.value=config.purchase_key;
        root.addEventListener('input',e=>{if(e.target!==newPreset){active=true;sync();}});
        base.addEventListener('change',()=>{
            active=true;populatePresets(newPreset);
            list.querySelectorAll('[data-unit-preset]').forEach(populatePresets);
            list.querySelectorAll('[data-unit-row]').forEach(row=>row.posUpdateUnitHint());
            choices();sync();
        });
        purchase.addEventListener('change',()=>{active=true;sync();});
        add.addEventListener('click',()=>{
            active=true;
            let i=1;const used=new Set(Array.from(list.children).map(r=>r.dataset.key));while(used.has('u'+i))i++;
            row({unit_key:'u'+i,label:'',factor:'',sale_price:'',barcode:''},newPreset.value);choices();sync();
            if(list.lastElementChild.querySelector('[data-unit-factor]').readOnly)list.lastElementChild.querySelector('[data-unit-label]').focus();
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
