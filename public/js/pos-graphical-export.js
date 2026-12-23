/* Export the same authorized series and visible summary, never screen HTML.
 * The PDF chart is native vector artwork, with a numbered legend/data table. */
(function(root){
    'use strict';
    const palette = [[18,102,76],[32,117,167],[190,121,32],[128,80,146],[174,72,83],[73,132,136],[95,113,48],[69,87,155]];
    function documentModel(payload, visible, formatted) {
        if (payload.points.length > 5000) {
            const error = new Error('Chart export limit'); error.publicMessage = payload.labels.limit; throw error;
        }
        const model = {...payload.document, sections: []};
        const points = payload.points.map(([label,raw,display],i)=>[i+1,label,formatted?display:raw]);
        model.sections.push({type:'table',title:payload.labels.details,columns:[payload.labels.index,...payload.columns],
            rows:points,numeric:[0,2],weights:[0.4,2,1],empty:payload.labels.empty});
        const summary = payload.summary.filter(row=>visible(row[3])).map(([name,raw,display])=>[name,formatted?display:raw]);
        if(summary.length)model.sections.push({type:'summary',title:payload.labels.summary,values:summary,emphasizeLast:false});
        model.graph = {kind:payload.kind,points:payload.points.map(([,raw])=>Number(raw)),title:payload.labels.chart};
        return model;
    }
    function pie(l, values) {
        const total=values.reduce((a,b)=>a+b,0);
        if(!values.length || values.length>24 || total<=0 || !Number.isFinite(total) || values.some(v=>v<0))return false;
        l.ensure(87);
        const doc=l.doc, x=l.w/2,y=l.y+40,r=35;
        let angle=-Math.PI/2;
        values.forEach((v,i)=>{
            if(!v)return;
            const a=angle, delta=v/total*2*Math.PI;
            const n=Math.max(1,Math.ceil(delta/(Math.PI/36)));
            const vertices=[[0,0],[Math.cos(a)*r,Math.sin(a)*r]];
            for(let j=1;j<=n;j++){const t=a+j/n*delta;vertices.push([Math.cos(t)*r,Math.sin(t)*r]);}
            const steps=vertices.slice(1).map((v,j)=>[v[0]-vertices[j][0],v[1]-vertices[j][1]]);
            doc.setFillColor(...palette[i%palette.length]).setDrawColor(255,255,255).setLineWidth(.22);
            doc.lines(steps,x,y,[1,1],'FD',true);
            if(delta>.22){const t=a+delta/2;l.block(String(i+1),x+Math.cos(t)*r*.72,y+Math.sin(t)*r*.72+1,8,8,true,[255,255,255],'center');}
            angle+=delta;
        });
        l.y+=84;return true;
    }
    // Signed plot for mixed/negative pie data, horizontal bars or ordinary bar/line.
    // A shared range across chunks prevents misleading scaling.
    function cartesian(l, values, kind) {
        if(!values.length)return;
        const horizontal=kind==='hbar'||kind==='pie';
        const min=Math.min(0,...values), max=Math.max(0,...values), span=(max-min)||1;
        const count=horizontal?16:24;
        for(let start=0;start<values.length;start+=count){
            const group=values.slice(start,start+count), h=horizontal?Math.max(35,group.length*5+8):66;
            l.ensure(h+12);
            const doc=l.doc,x=l.margin+20,y=l.y+4,w=l.content-26;
            const format=v=>Number(v.toPrecision(5)).toString();
            const along=v=>(v-min)/span;
            doc.setDrawColor(...l.colors.line).setLineWidth(.3);
            if(horizontal){
                const zero=x+w*along(0);doc.line(zero,y,zero,y+h-4);
                l.block(format(min),x,y+h,25,7,false,l.colors.muted,'left');
                l.block(format(max),x+w,y+h,25,7,false,l.colors.muted,'right');
                group.forEach((v,i)=>{
                    const barY=y+i*5, end=x+w*along(v);
                    doc.setFillColor(...palette[(start+i)%palette.length]).rect(Math.min(zero,end),barY,Math.max(.2,Math.abs(end-zero)),3,'F');
                    l.block(String(start+i+1),x-3,barY+2.6,11,7,false,l.colors.ink,'right');
                });
            }else{
                const zero=y+(1-along(0))*(h-7), pitch=w/group.length;
                doc.line(x,zero,x+w,zero);
                l.block(format(max),x-2,y+2,17,7,false,l.colors.muted,'right');
                l.block(format(min),x-2,y+h-7,17,7,false,l.colors.muted,'right');
                let previous;
                group.forEach((v,i)=>{
                    const px=x+pitch*(i+.5), py=y+(1-along(v))*(h-7);
                    doc.setFillColor(...palette[0]).setDrawColor(...palette[0]).setLineWidth(.6);
                    if(kind==='line'){
                        if(previous)doc.line(previous[0],previous[1],px,py);
                        doc.circle(px,py,1,'F');previous=[px,py];
                    }else doc.rect(px-pitch*.29,Math.min(zero,py),pitch*.58,Math.max(.2,Math.abs(zero-py)),'F');
                    l.block(String(start+i+1),px,y+h-1,pitch,7,false,l.colors.ink,'center');
                });
            }
            l.y+=h+9;
        }
    }
    function render(doc,data,fonts,bidiFactory){
        const l=root.posPrintCore.layout(doc,data,fonts,bidiFactory);
        l.cover();
        if(data.graph.points.length){
            l.heading(data.graph.title);
            if(data.graph.kind!=='pie'||!pie(l,data.graph.points))cartesian(l,data.graph.points,data.graph.kind);
        }
        for(const section of data.sections){
            l.heading(section.title);
            if(section.type==='table'){
                if(section.rows.length)l.addTable(section.columns,section.rows,[l.content*.105,l.content*.59,l.content*.305],true,9,1.4,section.numeric);
                else l.y+=l.block(section.empty,l.startX,l.y+3,l.content,9,false,l.colors.muted)+5;
            }else if(section.type==='summary')l.cards(section.values,false);
        }
        return l.finish();
    }
    if(typeof module==='object'&&module.exports)module.exports={documentModel,render};
    if(typeof document==='undefined')return;
    const dialog=document.getElementById('graphical-print-dialog'), source=document.getElementById('graphical-export-model');
    if(!dialog||!source||!root.posPrintCore)return;
    const payload=JSON.parse(source.textContent);
    const visible=key=>{
        const node=Array.from(document.querySelectorAll('#chart_report_summary [data-summary-key]')).find(n=>n.dataset.summaryKey===key);
        return node&&root.getComputedStyle(node).display!=='none';
    };
    root.posPrintCore.mountDialog(dialog,render,()=>documentModel(payload,visible,true));
    const button=document.getElementById('graphical-excel'),status=document.getElementById('graphical-export-status');
    button?.addEventListener('click',async()=>{
        button.disabled=true;status.textContent='';
        try{await root.posGridExport.writeWorkbook(documentModel(payload,visible,false),'graphical-report.xlsx');}
        catch(error){status.textContent=error.publicMessage||payload.labels.error;}
        finally{button.disabled=false;}
    });
})(typeof window!=='undefined'?window:globalThis);
