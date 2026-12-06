window.openEditModal = function (p) {
    document.getElementById('edit_id').value = p.id || '';
    document.getElementById('edit_name').value = p.name_product || '';
    document.getElementById('edit_price').value = p.price_product || '';
    document.getElementById('edit_volume').value = p.Volume_constraint || '';
    document.getElementById('edit_time').value = p.Service_time || '';
    var catSelect = document.getElementById('edit_cat');
    if (catSelect) {
        var category = p.category || '';
        var staleOption = catSelect.querySelector('option[data-stale-category="1"]');
        if (staleOption) {
            staleOption.parentNode.removeChild(staleOption);
        }
        var categoryFound = false;
        for (var c = 0; c < catSelect.options.length; c++) {
            if (catSelect.options[c].value === category) {
                categoryFound = true;
                break;
            }
        }
        if (category !== '' && !categoryFound) {
            var option = document.createElement('option');
            option.value = category;
            option.textContent = category;
            option.setAttribute('data-stale-category', '1');
            catSelect.appendChild(option);
        }
        catSelect.value = category;
    }
    document.getElementById('edit_agent').value = p.agent || '';
    document.getElementById('edit_note').value = p.note || '';
    document.getElementById('edit_limit_ip').value = p.limit_ip || 0;
    document.getElementById('edit_position').value = p.position || '';

    var sel = document.getElementById('edit_panel');
    if (sel) {
        for (var i = 0; i < sel.options.length; i++) {
            sel.options[i].selected = sel.options[i].value === (p.Location || '');
        }
    }

    openModal('editModal');
};
