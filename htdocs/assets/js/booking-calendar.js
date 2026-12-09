(() => {
    const root=document.getElementById('bookingDateCalendar'),dataNode=document.getElementById('bookingCalendarData'),core=window.ReservaBookingDates;
    if(!root||!dataNode||!core)return;
    const data=JSON.parse(dataNode.textContent),bookings=core.normalize(data.bookings),today=core.parse(data.today),byId=id=>document.getElementById(id);
    const ci=byId('check_in'),co=byId('check_out'),grid=byId('bcGrid');
    let start=core.parse(ci.value),end=core.parse(co.value),mode='start',focusDay=start??today;
    if(start!==null&&!core.canStart(start,today,bookings))start=null;
    if(start===null||!core.canEnd(end,start,today,bookings))end=null;
    ci.value=start===null?'':core.format(start);co.value=end===null?'':core.format(end);
    if(start!==null)mode='end';
    let monthDate=new Date((start??today)*core.dayMs);monthDate.setUTCDate(1);
    const monthLabel=new Intl.DateTimeFormat('en',{month:'long',year:'numeric',timeZone:'UTC'}),shortDate=new Intl.DateTimeFormat('en',{month:'short',day:'numeric',timeZone:'UTC'}),weekday=new Intl.DateTimeFormat('en',{weekday:'long',timeZone:'UTC'});
    const enabled=day=>mode==='end'&&start!==null&&day>start?core.canEnd(day,start,today,bookings):core.canStart(day,today,bookings);
    function commit(){
        ci.value=start===null?'':core.format(start);co.value=end===null?'':core.format(end);
        ci.dispatchEvent(new Event('change',{bubbles:true}));co.dispatchEvent(new Event('change',{bubbles:true}));
        byId('err-dates').style.display='none';
        if(typeof window.updateSummary==='function')window.updateSummary();
    }
    function summary(){
        [['Start',start],['End',end]].forEach(([prefix,day])=>{
            byId('bc'+prefix+'Date').textContent=day===null?'Select date':shortDate.format(new Date(day*core.dayMs));
            byId('bc'+prefix+'Week').textContent=day===null?(prefix==='Start'?'Arrival':'Departure'):weekday.format(new Date(day*core.dayMs));
        });
        byId('bcStart').setAttribute('aria-pressed',String(mode==='start'));byId('bcEnd').setAttribute('aria-pressed',String(mode==='end'));
        byId('bcStatus').textContent=start!==null&&end!==null?'Dates selected. You can adjust either date below.':mode==='end'?'Choose your check-out date.':'Choose your check-in date.';
        byId('bcNights').textContent=start!==null&&end!==null?`${end-start} ${end-start===1?'night':'nights'} selected`:'Unavailable dates are dimmed.';
    }
    function draw(keepFocus=false){
        root.classList.toggle('bc-has-range',start!==null&&end!==null);
        byId('bcMonth').textContent=monthLabel.format(monthDate);
        byId('bcPrev').disabled=monthDate.getUTCFullYear()===new Date(today*core.dayMs).getUTCFullYear()&&monthDate.getUTCMonth()===new Date(today*core.dayMs).getUTCMonth();
        grid.replaceChildren();
        const headings=document.createElement('div');headings.className='bc-weekdays';headings.setAttribute('role','row');
        ['Mon','Tue','Wed','Thu','Fri','Sat','Sun'].forEach(label=>{const item=document.createElement('span');item.setAttribute('role','columnheader');item.textContent=label;headings.append(item);});grid.append(headings);
        const first=monthDate.getTime()/core.dayMs,offset=(monthDate.getUTCDay()+6)%7;
        let tabDate=enabled(focusDay)?focusDay:null;
        if(tabDate===null||new Date(tabDate*core.dayMs).getUTCMonth()!==monthDate.getUTCMonth()){for(let i=0;i<31;i++){const day=first+i;if(enabled(day)){tabDate=day;break;}}}
        for(let row=0;row<6;row++){
            const week=document.createElement('div');week.className='bc-week';week.setAttribute('role','row');
            for(let col=0;col<7;col++){
                const day=first-offset+row*7+col,date=new Date(day*core.dayMs),button=document.createElement('button');
                button.type='button';button.className='bc-day';button.dataset.date=core.format(day);button.textContent=date.getUTCDate();button.disabled=!enabled(day);button.tabIndex=day===tabDate?0:-1;
                button.setAttribute('role','gridcell');button.setAttribute('aria-label',new Intl.DateTimeFormat('en',{dateStyle:'full',timeZone:'UTC'}).format(date)+(button.disabled?', unavailable':''));
                const selected=start!==null&&end!==null?day>=start&&day<=end:day===start;
                button.setAttribute('aria-selected',String(selected));
                if(day===today)button.setAttribute('aria-current','date');
                button.classList.toggle('bc-outside',date.getUTCMonth()!==monthDate.getUTCMonth());
                button.classList.toggle('bc-range',start!==null&&end!==null&&day>start&&day<end);
                button.classList.toggle('bc-range-start',day===start);button.classList.toggle('bc-range-end',day===end);
                week.append(button);
            }grid.append(week);
        }summary();if(keepFocus)grid.querySelector(`[data-date="${core.format(focusDay)}"]`)?.focus();
    }
    grid.addEventListener('click',event=>{
        const button=event.target.closest('button[data-date]');if(!button||button.disabled)return;
        const day=core.parse(button.dataset.date);focusDay=day;
        if(mode==='end'&&start!==null&&day>start){end=day;mode='end';}else{start=day;end=null;mode='end';}
        monthDate=new Date(day*core.dayMs);monthDate.setUTCDate(1);commit();draw(true);
    });
    grid.addEventListener('keydown',event=>{
        const button=event.target.closest('button[data-date]');if(!button)return;
        const increments={ArrowLeft:-1,ArrowRight:1,ArrowUp:-7,ArrowDown:7};let day=core.parse(button.dataset.date);
        if(event.key in increments)day+=increments[event.key];
        else if(event.key==='Home')day-=(new Date(day*core.dayMs).getUTCDay()+6)%7;
        else if(event.key==='End')day+=6-(new Date(day*core.dayMs).getUTCDay()+6)%7;
        else if(event.key==='PageUp'||event.key==='PageDown'){const date=new Date(day*core.dayMs),originalDay=date.getUTCDate();date.setUTCDate(1);date.setUTCMonth(date.getUTCMonth()+(event.key==='PageUp'?-1:1));const last=new Date(Date.UTC(date.getUTCFullYear(),date.getUTCMonth()+1,0)).getUTCDate();date.setUTCDate(Math.min(originalDay,last));day=date.getTime()/core.dayMs;}
        else return;
        event.preventDefault();const direction=day<focusDay?-1:1;
        for(let i=0;i<366&&!enabled(day);i++)day+=direction;
        if(!enabled(day))return;focusDay=day;monthDate=new Date(day*core.dayMs);monthDate.setUTCDate(1);draw(true);
    });
    byId('bcPrev').addEventListener('click',()=>{monthDate.setUTCMonth(monthDate.getUTCMonth()-1);draw();});
    byId('bcNext').addEventListener('click',()=>{monthDate.setUTCMonth(monthDate.getUTCMonth()+1);draw();});
    byId('bcStart').addEventListener('click',()=>{mode='start';draw();});
    byId('bcEnd').addEventListener('click',()=>{mode=start===null?'start':'end';draw();});
    byId('bcClear').addEventListener('click',()=>{start=end=null;mode='start';commit();draw();});
    byId('bcNativeDates').hidden=true;root.hidden=false;draw();
})();
