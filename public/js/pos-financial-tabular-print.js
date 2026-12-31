/* Reports are already authorized and loaded in memory by the report controller.
 * Print the filtered, sorted data model (all pages), never the HTML screen. */
(function(root){
    'use strict';
    const dialog = document.getElementById('financial-tabular-print-dialog');
    const source = document.getElementById('financial-tabular-model');
    if (!dialog || !source || !root.posPrintCore) return;
    const payload = JSON.parse(source.textContent);
    const labels = payload.labels;
    function plain(value) {
        if (value == null) return '—';
        // Inert template: never attach markup, invoke scripts, or expose hrefs.
        const template = document.createElement('template');
        template.innerHTML = String(value);
        template.content.querySelectorAll('script,style,button,[aria-hidden=true]').forEach(node => node.remove());
        return template.content.textContent.trim();
    }
    function allowed(col) {
        return plain(col.title) && !col.checkbox && !['edit','delete','checkbox'].includes(String(col.field));
    }
    function table(columns,rows,title) {
        const numeric = columns.map((c,i)=>/^(quantity|total|subtotal|tax|cost|profit|amount|trans_amount|trans_sales)$/.test(c.field)||plain(c.title)===labels.barcode?i:-1).filter(i=>i>=0);
        return {type:'table',title,columns:columns.map(c=>plain(c.title)),rows,numeric,weights:columns.map(c=>[labels.name,labels.description,labels.barcode].includes(plain(c.title))?1.55:1),empty:labels.empty};
    }
    const provider=scope=>{
        const grid = root.jQuery('#table');
        const rows = grid.bootstrapTable('getData',{useCurrentPage:false,unfiltered:false,includeHiddenRows:false});
        const cols = grid.bootstrapTable('getVisibleColumns').filter(allowed);
        if (!cols.length) throw new Error('No visible columns');
        const search = grid.bootstrapTable('getOptions').searchText || '';
        const doc={...payload.document,sections:[],orientation:cols.length>7?'landscape':'portrait'};
        if (search) doc.sections.push({type:'text',text:labels.search+': '+search});
        doc.sections.push(table(cols,rows.map(r=>cols.map(c=>plain(r[c.field]))),labels.summary));
        if (scope==='all') {
            for (const [data,head,heading] of [[payload.details,payload.detailHeaders,labels.details],[payload.rewards,payload.rewardHeaders,labels.rewards]]) {
                const hiddenCost = document.querySelector('#reportWorkspace.rw-cost-hidden');
                const costTitles = hiddenCost ? new Set((grid.bootstrapTable('getOptions').columns || []).flat().filter(col=>['cost','profit','cost_price'].includes(col.field)).map(col=>plain(col.title))) : new Set();
                const detailCols = Object.entries(head).map(([field,title])=>({field,title})).filter(col=>allowed(col) && !costTitles.has(plain(col.title)));
                if (!detailCols.length || !Object.keys(data).length) continue;
                const details = [];
                for (const row of rows) {
                    const key = plain(row.id ?? row[0]).replace(/^(POS|RECV)\s*/,'');
                    for (const entry of data[key] || []) details.push([key,...detailCols.map(c=>plain(entry[c.field]))]);
                }
                doc.sections.push(table([{field:'id',title:labels.id},...detailCols],details,heading));
                if(detailCols.length>=7)doc.orientation='landscape';
            }
        }
        // The period totals are not recalculated from formatted display strings.
        // Include only totals currently visible on the report.
        const summaries = payload.summary.filter((_,i)=>{
            const node=document.querySelectorAll('#report_summary .summary_row')[i];
            return node && root.getComputedStyle(node).display!=='none';
        });
        if (summaries.length) {
            if(search)doc.sections.push({type:'text',text:labels.filtered});
            doc.sections.push({type:'summary',title:labels.periodTotals,values:summaries,emphasizeLast:false});
        }
        if(doc.sections.reduce((n,s)=>n+(s.rows?.length||0),0)>5000){
            const error=new Error('Too many rows');error.publicMessage=labels.limit;throw error;
        }
        return doc;
    };
    dialog.posDocumentProvider=provider;
    root.posPrintCore.mountDialog(dialog,root.posPrintCore.build,provider);
})(window);
