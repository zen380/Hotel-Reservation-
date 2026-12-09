(() => {
    'use strict';
    const dialog=document.getElementById('stayPackageDialog'); if(!dialog)return;
    const data=JSON.parse(document.getElementById('stay-package-data').textContent);
    const form=document.getElementById('stayPackageEditor');
    const name=form.elements.package_name, hours=form.elements.duration_hours, active=form.elements.is_active;
    const error=document.getElementById('stayPackageError');
    let opener;
    const money=v=>'₱'+Number(v).toLocaleString('en-PH',{minimumFractionDigits:2,maximumFractionDigits:2});
    function preview(){
        let count=0;
        const prices=document.getElementById('packagePreviewPrices');prices.replaceChildren();
        form.querySelectorAll('[data-rate-type]').forEach(row=>{
            const toggle=row.querySelector('[type=checkbox]'), price=row.querySelector('[type=number]');
            price.disabled=!toggle.checked;price.required=toggle.checked;
            if(toggle.checked){
                count++; const item=document.createElement('li');
                item.textContent=row.dataset.rateType+' · '+(price.validity.valid && price.value?money(price.value):'Enter a valid total price');prices.append(item);
            }
        });
        active.setCustomValidity(active.checked && !count?'Choose at least one room type and enter its package price.':'');
        if(!count){const item=document.createElement('li');item.textContent='Choose a room type to preview its price.';prices.append(item);}
        document.getElementById('packagePreviewName').textContent=name.value.trim()||'Package name';
        document.getElementById('packagePreviewDuration').textContent=(hours.value||'—')+'-hour stay';
        document.getElementById('packagePreviewStatus').textContent=active.checked?'Active — offered for priced room types, subject to room availability.':'Inactive — unavailable for new bookings.';
    }
    function open(packageData={}, trigger=null, message=''){
        opener=trigger;form.reset();form.elements.package_id.value=packageData.id||packageData.package_id||0;
        name.value=packageData.name??packageData.package_name??'';hours.value=packageData.duration_hours??3;
        active.checked=!!Number(packageData.is_active||0);
        const rates=packageData.rates&&typeof packageData.rates==='object'?packageData.rates:{};
        const enabled=Array.isArray(packageData.enabled_types)?packageData.enabled_types:[];
        form.querySelectorAll('[data-rate-type]').forEach(row=>{
            const type=row.dataset.rateType;
            row.querySelector('[type=checkbox]').checked=packageData.rate_selection==='explicit'?enabled.includes(type):Number(rates[type])>0;
            row.querySelector('[type=number]').value=rates[type]??'';
        });
        error.textContent=message;error.hidden=!message;
        document.getElementById('stayPackageDialogTitle').textContent=Number(form.elements.package_id.value)?'Edit package':'Add package';
        preview();dialog.showModal();name.focus();
    }
    document.querySelector('[data-package-new]')?.addEventListener('click',event=>open({},event.currentTarget));
    document.querySelectorAll('[data-package-edit]').forEach(button=>button.addEventListener('click',()=>{
        const item=data.packages.find(p=>Number(p.id)===Number(button.dataset.packageEdit));if(item)open(item,button);
    }));
    dialog.querySelectorAll('[data-package-close]').forEach(button=>button.addEventListener('click',()=>dialog.close()));
    dialog.addEventListener('close',()=>opener?.focus());
    form.addEventListener('input',preview);form.addEventListener('change',preview);
    if(data.draft)open(data.draft,document.querySelector('[data-package-new]'),data.error);
})();
