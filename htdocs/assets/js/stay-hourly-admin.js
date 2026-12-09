(() => {
    'use strict';
    const dialog=document.getElementById('stayHourlyDialog');if(!dialog)return;
    const data=JSON.parse(document.getElementById('stay-hourly-data').textContent),form=document.getElementById('stayHourlyEditor');
    const opener=document.getElementById('editHourlyRates'),error=document.getElementById('stayHourlyError');
    const rows=[...form.querySelectorAll('[data-hourly-type]')];
    const money=value=>'₱'+Number(value).toLocaleString('en-PH',{minimumFractionDigits:2,maximumFractionDigits:2});
    function preview(){
        rows.forEach(row=>{
            const toggle=row.querySelector('[type=checkbox]'),price=row.querySelector('[type=number]');
            price.disabled=!toggle.checked;price.required=toggle.checked;
            row.querySelector('[data-hourly-example]').textContent=!toggle.checked?'Disabled for new short stays.':price.value&&price.validity.valid?'Example: 3 hours × '+money(price.value)+' = '+money(Number(price.value)*3):'Enter a valid price for one hour.';
        });
    }
    function open(draft=null,message=''){
        form.reset();
        const rates=draft?.hourly_rates&&typeof draft.hourly_rates==='object'?draft.hourly_rates:data.rates;
        const enabled=draft?(Array.isArray(draft.enabled_types)?draft.enabled_types:[]):Object.keys(data.rates);
        rows.forEach(row=>{
            const type=row.dataset.hourlyType;row.querySelector('[type=checkbox]').checked=enabled.includes(type);
            row.querySelector('[type=number]').value=rates[type]??'';
        });
        error.textContent=message;error.hidden=!message;preview();dialog.showModal();rows[0]?.querySelector('[type=checkbox]').focus();
    }
    opener.addEventListener('click',()=>open());
    dialog.querySelectorAll('[data-hourly-close]').forEach(button=>button.addEventListener('click',()=>dialog.close()));
    dialog.addEventListener('close',()=>opener.focus());form.addEventListener('input',preview);form.addEventListener('change',preview);
    if(data.draft)open(data.draft,data.error);
})();
