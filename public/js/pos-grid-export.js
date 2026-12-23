/* Unified export for authorized grid data. PDF uses posPrintCore, XLSX is
 * written locally with explicit text/number cells, never executable formulas. */
(function(root){
    'use strict';
    const configNode=document.getElementById('pos-grid-export-config');
    if(!configNode)return;
    const config=JSON.parse(configNode.textContent), labels=config.labels;
    const limit=5000, numericFields=/^(amount|amount_due|paid_amount|remaining_amount|cost_price|unit_price|quantity|price|subtotal|total|tax_amount|tax|profit|cost|discount|outstanding|overdue|balance|payment_amount|trans_amount|trans_sales|rate|delta|safe|nearest|old|new|invoice_total|open_amount_cash|transfer_amount_cash|closed_amount_.*|total_quantity|items_purchased)$/;
    const excluded=new Set(['checkbox','edit','delete','actions','action','inventory','stock','item_pic','messages','receipt','invoice','plugin_action','action_buttons']);
    const blocked='script,style,button,form,input,select,textarea,details,[aria-hidden=true],.sr-only,.pos-credit-mobile-label,.pos-stock-cell-label,.report-label,.people-row-menu,[popover],.btn,.glyphicon';
    const clean=s=>String(s??'').replace(/[\r\n\t]+/g,' ').replace(/\s+/g,' ').trim();
    function plain(value){
        if(value==null)return '';
        if(typeof value==='number'||typeof value==='boolean')return String(value);
        const template=document.createElement('template');template.innerHTML=String(value);
        template.content.querySelectorAll(blocked).forEach(node=>node.remove());
        return clean(template.content.textContent);
    }
    function cellText(cell){
        const copy=cell.cloneNode(true);copy.querySelectorAll(blocked).forEach(x=>x.remove());
        return clean(copy.textContent);
    }
    const publicError=message=>Object.assign(new Error(message),{publicMessage:message});
    function sameUrl(path){
        const url=new URL(path,document.baseURI);
        if(url.origin!==location.origin||!['http:','https:'].includes(url.protocol)) throw publicError(labels.invalid);
        return url;
    }
    async function fetchJSON(path,signal){
        const res=await fetch(sameUrl(path),{credentials:'same-origin',cache:'no-store',redirect:'error',signal,headers:{Accept:'application/json'}});
        if(!res.ok){let data;try{data=await res.json();}catch(_){}throw publicError(data?.error||labels.invalid);}
        return res.json();
    }
    function documentFor(title,columns,rows,options={}){
        if(!columns.length || rows.length>limit)throw publicError(rows.length>limit?labels.limit:labels.invalid);
        const groups=[];
        if(columns.length<=16)groups.push(columns.map((c,i)=>i));
        else for(let i=1;i<columns.length;i+=15)groups.push([0,...columns.map((_,j)=>j).slice(i,i+15)]);
        if(groups.length*rows.length>limit)throw publicError(labels.limit);
        const tables=groups.map(group=>({type:'table',columns:group.map(i=>columns[i].title),rows:rows.map(row=>group.map(i=>row[i])),
            numeric:group.map((i,j)=>columns[i].numeric?j:-1).filter(i=>i>=0),empty:labels.empty}));
        return {...config.base,title:title||labels.table||labels.export,orientation:columns.length>7?'landscape':'portrait',scopeLabel:options.scope||labels.all,sections:[...(options.note?[{type:'text',text:options.note}]:[]),...tables]};
    }
    function filename(name,ext){
        return (String(name||'report').replace(/[\\/:*?"<>|\u0000-\u001f]/g,'-').slice(0,90).trim()||'report')+'.'+ext;
    }
    function heading(table){
        const id=table.getAttribute('aria-labelledby');
        const own=id&&document.getElementById(id);
        const section=table.closest('section');
        const sectionTitle=section?.querySelector('h1,h2,h3');
        const pageTitle=document.querySelector('#page_title,h1,main h2');
        return clean(own?.textContent||sectionTitle?.textContent||pageTitle?.textContent||document.title);
    }
    function dropdownStatus(message,error=false) {
        const status=document.getElementById('pos-grid-export-status')||document.createElement('p');
        status.id='pos-grid-export-status';status.className='pos-grid-export-status print_hide';status.setAttribute('role','status');
        status.textContent=message;status.classList.toggle('text-danger',error);
        if(!status.isConnected) document.body.append(status);
        clearTimeout(status._timer);status._timer=setTimeout(()=>status.remove(),6500);
    }

    // Preserve strings, including leading zero barcodes, and parse only explicit
    // numeric columns, with locale separators and currency symbols removed.
    function excelNumber(value,doc){
        let s=String(value??'').replace(/[\u061c\u200e\u200f\u202a-\u202e\u2066-\u2069]/g,'').trim();
        s=s.replace(/[٠-٩۰-۹]/g,c=>String('٠١٢٣٤٥٦٧٨٩۰۱۲۳۴۵۶۷۸۹'.indexOf(c)%10)).replace(/−/g,'-');
        const symbol=config.currencySymbol, code=doc.currency;
        for(const token of [symbol,code].filter(Boolean)){
            if(s.startsWith(token))s=s.slice(token.length).trim();
            else if(s.endsWith(token))s=s.slice(0,-token.length).trim();
            else if(s.startsWith('-'+token))s='-'+s.slice(token.length+1).trim();
        }
        let group=',',decimal='.';
        try {const parts=new Intl.NumberFormat(config.numberLocale.replace(/_/g,'-')).formatToParts(1234.5);
            group=parts.find(p=>p.type==='group')?.value||group;decimal=parts.find(p=>p.type==='decimal')?.value||decimal;
        }catch(_){}
        s=s.replace(/\u066c/g,group).replace(/\u066b/g,decimal);
        // Plain decimal tokens from service models are not locale-formatted.
        if(decimal!=='.' && /^[+-]?\d+\.\d+$/.test(s))return null; // ambiguous locale/decimal: preserve rather than misstate
        if(!/^[+-]?\d+(?:\.\d+)?$/.test(s)){
            if(group&&group!==decimal)s=s.split(group).join('');
            s=s.replace(/[\u00a0\u202f ]+/g,'');
            if(decimal!=='.')s=s.replace(decimal,'.');
        }
        if(!/^[+-]?\d+(?:\.\d+)?$/.test(s)||s.replace(/[^0-9]/g,'').length>15)return null;
        const n=Number(s);return Number.isFinite(n)?n:null;
    }
    function sheetName(name,index,used){
        const base=clean(name||labels.sheet).replace(/[\\/:?*\[\]]/g,' ').slice(0,27)||'Data';
        let candidate=base,i=index+1;
        while(used.has(candidate))candidate=base.slice(0,26)+' '+i++;
        used.add(candidate);return candidate;
    }
    async function writeWorkbook(doc,name){
        if(!root.XLSX)throw publicError(labels.invalid);
        const total=doc.sections.reduce((n,s)=>n+(s.rows?.length||0),0);
        if(total>limit)throw publicError(labels.limit);
        const book=root.XLSX.utils.book_new(), used=new Set();
        book.Workbook={Views:[{RTL:Boolean(doc.rtl)}]};
        function append(title,rows,numeric=[],table=false){
            const values=rows.map((r,i)=>r.map((v,j)=>{
                if(i>0&&numeric.includes(j)){const n=excelNumber(v,doc);if(n!==null)return n;}
                return String(v??'');
            }));
            const ws=root.XLSX.utils.aoa_to_sheet(values);
            ws['!cols']=Array.from({length:Math.max(1,...values.map(r=>r.length))},(_,i)=>({wch:Math.min(45,Math.max(12,...values.map(r=>String(r[i]??'').length+2)))}));
            if(table && values.length)ws['!autofilter']={ref:root.XLSX.utils.encode_range({s:{r:0,c:0},e:{r:values.length-1,c:values[0].length-1}})};
            root.XLSX.utils.book_append_sheet(book,ws,sheetName(title,book.SheetNames.length,used));
        }
        const info=[[doc.storeName||'',doc.title||''],[doc.subtitle||'',doc.period||''],[doc.scopeLabel||'',doc.currency||'']];
        for(const section of doc.sections)if(section.type==='text')info.push([section.text]);
        append(labels.metadata,info);
        for(const section of doc.sections){
            if(section.type==='table')append(section.title||labels.sheet,[section.columns,...section.rows],section.numeric||[],true);
            else if(section.type==='summary')append(section.title||labels.summary,[[labels.data||labels.sheet,labels.summary],...section.values],[1]);
        }
        root.XLSX.writeFile(book,name||filename(doc.title,'xlsx'),{compression:true,bookType:'xlsx'});
        dropdownStatus(labels.saved);
        return book;
    }

    function columnsOf(grid){
        return grid.bootstrapTable('getVisibleColumns').filter(col=>!col.checkbox&&!col.radio&&!excluded.has(String(col.field))&&plain(col.title))
            .map(col=>({field:col.field,title:plain(col.title),numeric:numericFields.test(String(col.field))}));
    }
    async function bootstrapDocument(table,signal){
        const grid=root.jQuery(table), opts=grid.bootstrapTable('getOptions'), cols=columnsOf(grid);
        let rows;
        if(opts.sidePagination==='server'){
            const raw={limit:limit+1,offset:0,search:opts.searchText||'',sort:opts.sortName,order:opts.sortOrder||'asc'};
            const params=opts.queryParams.call(opts,raw);
            if(params===false)throw publicError(labels.invalid);
            const url=sameUrl(opts.url);
            // Use exactly the existing query function for stock location/date filters.
            // Retain search and sort, never attempt an unapproved alternate data source.
            for(const [key,value] of Object.entries(params||raw)){
                if(value==null)continue;
                if(Array.isArray(value))for(const item of value)url.searchParams.append(key+'[]',String(item));
                else url.searchParams.set(key,String(value));
            }
            const result=await fetchJSON(url,signal), total=Number(result.total);
            if(!Number.isSafeInteger(total)||total<0||!Array.isArray(result.rows))throw publicError(labels.invalid);
            if(total>limit)throw publicError(labels.limit);
            if(result.rows.length!==total)throw publicError(labels.invalid); // never silently return a truncated report
            rows=result.rows;
        }else{
            rows=grid.bootstrapTable('getData',{useCurrentPage:false,unfiltered:false,includeHiddenRows:false});
        }
        if(!Array.isArray(rows))throw publicError(labels.invalid);
        const filterText=opts.searchText?labels.search+': '+opts.searchText:'';
        return documentFor(heading(table),cols,rows.map(row=>cols.map(c=>plain(row[c.field]))),{note:filterText});
    }

    function subset(doc,indices){
        const sections=doc.sections.map(section=>{
            if(section.type!=='table')return section;
            const selected=indices.filter(i=>i<section.columns.length);
            return {...section,columns:selected.map(i=>section.columns[i]),rows:section.rows.map(r=>selected.map(i=>r[i])),
                weights:selected.map(i=>section.weights?.[i]||1),numeric:selected.map((i,j)=>(section.numeric||[]).includes(i)?j:-1).filter(i=>i>=0)};
        });
        if(sections.some(s=>s.type==='table'&&!s.columns.length))throw publicError(labels.invalid);
        return {...doc,sections};
    }
    async function localDocument(table,signal){
        const snap=table.posExportSnapshot?.();
        if(!snap)throw publicError(labels.invalid);
        const url=table.dataset.exportUrl;
        // Page-local text search is expressly a search of this page only.
        // With no local search, a server-backed list exports every matching row.
        if(url&&!snap.search){
            return subset(await fetchJSON(url,signal),snap.exportIndices?snap.indices.map(i=>snap.exportIndices.indexOf(i)).filter(i=>i>=0):snap.indices);
        }
        const headers=snap.indices.map(i=>({title:snap.names[i],numeric:numericFields.test(snap.fields[i]||'')||snap.rows.some(r=>r.cells[i]?.hasAttribute('data-sort-value')&&/^[+-]?\d+(?:\.\d+)?$/.test(r.cells[i].dataset.sortValue))}));
        return documentFor(heading(table),headers,snap.rows.map(row=>snap.indices.map(i=>cellText(row.cells[i]))),{
            scope:snap.mode==='local'?labels.all:labels.page,note:snap.search?labels.search+': '+snap.search:''});
    }
    let activeProvider=null, activeName='report';
    let globalDialog=null;
    function showDialog(provider,name){
        if(!globalDialog){
            const template=document.getElementById('pos-grid-export-template');
            document.body.append(template.content.cloneNode(true));
            globalDialog=document.getElementById('pos-grid-export-dialog');
            root.posPrintCore.mountDialog(globalDialog,root.posPrintCore.build,scope=>activeProvider(scope));
        }
        activeProvider=provider;activeName=name;
        globalDialog.querySelector('[data-print-part=download]').download=filename(name,'pdf');
        document.getElementById('pos-grid-export-launch').click();
    }
    function financialDialog(table){
        const specific=table.id==='table'&&document.querySelector('[data-financial-print-source][data-mode=grid], [data-financial-print-source][data-mode=local]');
        if(specific)return document.getElementById(specific.dataset.dialog);
        if(table.dataset.reportSection || table.closest('[data-report-section]')){
            const source=document.querySelector('[data-financial-print-source][data-mode=supplier]');
            if(source)return document.getElementById(source.dataset.dialog);
        }
        return null;
    }
    async function financialDocument(dialog){
        const scope=new FormData(dialog.querySelector('form')).get('scope');
        if(dialog.posDocumentProvider)return dialog.posDocumentProvider(scope);
        dialog.posPrepareDocument?.();
        const url=sameUrl(dialog.dataset.url);
        if(scope)url.searchParams.set('scope',scope);
        return fetchJSON(url);
    }
    async function run(table,type,button){
        const related=financialDialog(table);
        if(related){
            const launch=document.getElementById(related.dataset.launch);
            if(type==='pdf'){launch.click();return;}
            // The report's own dialog retains the same scope/visible-column controls.
            launch.click();
            const excel=related.querySelector('[data-print-part=excel]');
            if(excel){if(!related.querySelector('[name=scope]'))excel.click();else excel.focus();}
            return;
        }
        const provider=table.posExportSnapshot?()=>localDocument(table):()=>bootstrapDocument(table);
        if(type==='pdf'){showDialog(provider,heading(table));return;}
        if(button?.dataset.exportBusy==='1')return;
        if(button)button.dataset.exportBusy='1';
        try{dropdownStatus(labels.preparing);const doc=await provider();await writeWorkbook(doc,filename(doc.title,'xlsx'));}
        catch(e){dropdownStatus(e.publicMessage||labels.invalid,true);}
        finally{if(button)delete button.dataset.exportBusy;}
    }
    // Capture the existing BootstrapTable export menu before its old DOM
    // exporter toggles pages, columns or view modes. Extra legacy formats remain intact.
    document.addEventListener('click',event=>{
        const item=event.target.closest('.export [data-type],.export[data-type]');
        if(!item||!['pdf','excel','xlsx','xls'].includes(item.dataset.type))return;
        const wrapper=item.closest('.bootstrap-table');
        const table=wrapper?.querySelector('.fixed-table-body > table');
        if(!table)return;
        event.preventDefault();event.stopImmediatePropagation();
        // Close the old popup without triggering the old export handler.
        item.closest('.export')?.classList.remove('open');
        item.closest('.export')?.querySelector('[aria-expanded]')?.setAttribute('aria-expanded','false');
        run(table,item.dataset.type==='pdf'?'pdf':'xlsx',item);
    },true);
    document.addEventListener('click',async event=>{
        const button=event.target.closest('[data-print-part=excel]');
        if(!button)return;
        const dialog=button.closest('dialog');
        if(!dialog||button.disabled)return;
        button.disabled=true;
        const status=dialog.querySelector('[data-print-part=status]');
        try{status.textContent=labels.preparing;const doc=await financialDocument(dialog);await writeWorkbook(doc,filename(doc.title,'xlsx'));status.textContent=labels.saved;}
        catch(e){status.textContent=e.publicMessage||labels.invalid;}
        finally{button.disabled=false;}
    });
    function mountLocal(table,toolbar){
        if(table.hasAttribute('data-no-export'))return;
        const group=document.createElement('details');group.className='pos-grid-export-menu';
        const label=document.createElement('summary');label.className='btn btn-default btn-sm';label.textContent=labels.export;
        const choices=document.createElement('div');choices.className='pos-grid-export-choices';
        for(const type of ['pdf','xlsx']){
            const button=document.createElement('button');button.type='button';button.className='btn btn-default btn-sm';button.textContent=type==='pdf'?labels.pdf:labels.excel;
            button.dataset.gridFormat=type;
            button.addEventListener('click',()=>{group.open=false;run(table,type,button);});
            choices.append(button);
        }
        group.append(label,choices);toolbar.append(group);
    }
    root.posGridExport=Object.freeze({writeWorkbook,mountLocal,documentFor,plain});
    // The retained legacy UI has no enhanced grid adapter. The authorized
    // displayed rows can still be exported, with an explicit page-only scope.
    document.querySelectorAll('table[data-pos-grid]:not([data-no-export])').forEach(table=>{
        const mode=table.dataset.posGrid;
        if(mode==='style')return;
        let toolbar=table.posExportToolbar;
        if(!toolbar){
            const header=table.tHead?.rows[0];
            if(!header||!table.tBodies.length)return;
            const cols=Array.from(header.cells), rows=Array.from(table.tBodies[0].rows);
            if(!rows.length||rows.some(row=>row.cells.length!==cols.length))return;
            toolbar=document.createElement('div');toolbar.className='pos-table-toolbar print_hide';table.before(toolbar);
            table.posExportSnapshot=()=>({mode,search:'',rows,names:cols.map(cellText),fields:cols.map(c=>c.dataset.posField||''),
                exportIndices:cols.map((c,i)=>c.hasAttribute('data-export-exclude')||c.dataset.posField==='actions'?-1:i).filter(i=>i>=0),
                indices:cols.map((c,i)=>c.hasAttribute('data-export-exclude')||c.dataset.posField==='actions'||!cellText(c)?-1:i).filter(i=>i>=0)});
        }
        mountLocal(table,toolbar);
    });
})(window);
