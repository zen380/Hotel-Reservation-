(() => {
    const editors=new Map();
    document.querySelectorAll('[data-amenity-editor]').forEach(root=>{
        const mode=root.dataset.amenityEditor,input=root.querySelector('.am-name'),group=root.querySelector('.am-options'),save=root.querySelector('.am-save'),cancel=root.querySelector('.am-cancel'),message=root.querySelector('.am-message');
        const defaults=[...group.querySelectorAll('input[name="amenities[]"]')].map(node=>node.value);
        let items=[],editing=null;
        const key=value=>value.trim().toLocaleLowerCase();
        const clear=()=>{editing=null;input.value='';input.setCustomValidity('');save.textContent='Add amenity';root.querySelector('.am-input-label').textContent='Add an amenity';cancel.hidden=true;};
        const count=()=>{root.querySelector('.am-count').textContent=`${items.filter(item=>item.checked).length} selected · Included on the room card and in View details.`;};
        function render(){
            defaults.forEach(label=>{if(!items.some(item=>key(item.label)===key(label)))items.push({label,checked:false});});
            group.replaceChildren();
            items.forEach(item=>{
                const wrapper=document.createElement('div');wrapper.className='am-option';
                const label=document.createElement('label');label.className='amenity-chip-label';
                const checkbox=document.createElement('input');checkbox.type='checkbox';checkbox.name='amenities[]';checkbox.value=item.label;checkbox.checked=item.checked;
                checkbox.addEventListener('change',()=>{item.checked=checkbox.checked;input.setCustomValidity('');count();});
                const text=document.createElement('span');text.className='amenity-chip-pill';text.textContent=item.label;label.append(checkbox,text);
                const rename=document.createElement('button');rename.type='button';rename.className='am-rename';rename.setAttribute('aria-label',`Rename ${item.label}`);rename.title=`Rename ${item.label}`;
                rename.innerHTML='<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><path d="m16 3 5 5M4 15 16 3l5 5L9 20l-6 1 1-6Z"/></svg>';
                rename.addEventListener('click',()=>{editing=item;input.value=item.label;input.setCustomValidity('');save.textContent='Save name';root.querySelector('.am-input-label').textContent='Rename amenity';cancel.hidden=false;input.focus();input.select();});
                wrapper.append(label,rename);group.append(wrapper);
            });count();
        }
        function commit(){
            const name=input.value.trim();
            if(!name||[...name].length>60||/[,;<>\u0000-\u001f\u007f]/u.test(name)){input.setCustomValidity('Use 1–60 characters without commas, semicolons or HTML.');input.reportValidity();return;}
            const duplicate=items.find(item=>key(item.label)===key(name));
            if(items.filter(item=>item.checked).length>=32&&!duplicate?.checked&&!editing?.checked){input.setCustomValidity('Choose up to 32 amenities.');input.reportValidity();return;}
            const previous=items.map(item=>({...item})),previousEditing=editing?.label;
            if(editing){
                if(duplicate&&duplicate!==editing){duplicate.checked=true;items=[duplicate,...items.filter(item=>item!==editing&&item!==duplicate)];}
                else{editing.label=name;editing.checked=true;items=[editing,...items.filter(item=>item!==editing)];}
            }else if(duplicate){duplicate.checked=true;items=[duplicate,...items.filter(item=>item!==duplicate)];}
            else items.unshift({label:name,checked:true});
            if([...items.filter(item=>item.checked).map(item=>item.label).join(',')].length>500){items=previous;editing=items.find(item=>item.label===previousEditing)||null;render();input.setCustomValidity('Keep the combined amenity names within 500 characters.');input.reportValidity();return;}
            message.textContent=editing?'Amenity name updated. Save the room to apply it.':'Amenity added. Save the room to apply it.';
            clear();render();input.focus();
        }
        save.addEventListener('click',commit);cancel.addEventListener('click',()=>{clear();input.focus();});
        input.addEventListener('input',()=>input.setCustomValidity(''));
        input.addEventListener('keydown',event=>{if(event.key==='Enter'){event.preventDefault();commit();}});
        root.closest('form').addEventListener('submit',event=>{
            let error='';
            if(input.value.trim())error='Use Add amenity or Save name before saving this room.';
            else if(items.filter(item=>item.checked).length>32||[...items.filter(item=>item.checked).map(item=>item.label).join(',')].length>500)error='Choose up to 32 amenities, with combined names within 500 characters.';
            if(error){event.preventDefault();input.setCustomValidity(error);input.reportValidity();}
        });
        const reset=selected=>{clear();message.textContent='';items=[];selected.forEach(label=>{label=label.trim();if(label&&!items.some(item=>key(item.label)===key(label)))items.push({label,checked:true});});render();};
        editors.set(mode,reset);reset([]);
    });
    window.ReservaRoomAmenities={reset:(mode,selected=[])=>editors.get(mode)?.(selected)};
})();
