(function(root){
    const dayMs=86400000;
    const format=day=>new Date(day*dayMs).toISOString().slice(0,10);
    function parse(value){
        if(!/^\d{4}-\d{2}-\d{2}$/.test(value||''))return null;
        const date=new Date(value+'T00:00:00Z'),day=date.getTime()/dayMs;
        return Number.isFinite(day)&&Number.isInteger(day)&&format(day)===value?day:null;
    }
    const normalize=rows=>rows.map(row=>({start:parse(row.check_in),end:parse(row.check_out)})).filter(row=>row.start!==null&&row.end!==null&&row.end>row.start);
    const canStart=(day,today,bookings)=>day!==null&&day>=today&&!bookings.some(row=>day>=row.start&&day<row.end);
    const canEnd=(day,start,today,bookings)=>start!==null&&day>start&&canStart(start,today,bookings)&&!bookings.some(row=>start<row.end&&day>row.start);
    const api={parse,format,normalize,canStart,canEnd,dayMs};
    if(typeof module!=='undefined'&&module.exports)module.exports=api;
    else root.ReservaBookingDates=api;
})(typeof window!=='undefined'?window:globalThis);
