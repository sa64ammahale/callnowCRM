(() => {
    const bell = document.getElementById('crmNoticeBell');
    if (!bell) return;
    const byId = id => document.getElementById(id);
    const base = new URL(bell.dataset.base.replace(/\/?$/, '/'), location.origin);
    const page = byId('crmInbox');
    let offset = 0, loading = false, pending = false, modal = null;
    let renderedItems = null;
    function element(tag, text, css) {
        const node = document.createElement(tag);
        node.textContent = text;
        node.className = css || '';
        return node;
    }
    function button(label, handler) {
        const node = element('button', label, 'btn btn-sm btn-outline-secondary me-1');
        node.type = 'button';
        node.onclick = handler;
        return node;
    }
    async function request(params, post = false) {
        const url = new URL(bell.dataset.endpoint, location.origin);
        const options = {cache:'no-store'};
        if (post) {
            options.method = 'POST';
            options.body = new URLSearchParams({...params, csrf_token:bell.dataset.token});
        } else url.search = new URLSearchParams(params);
        const response = await fetch(url, options);
        if (!response.ok) throw new Error('Notifications could not be loaded.');
        return response.json();
    }
    async function change(action, id) {
        try { await request({action, id}, true); await refresh(); return true; }
        catch { window.crmShowToast?.('Unable to update notification. Please retry.', 'danger'); return false; }
    }
    const expanded = new Set();
    function row(item, full) {
        const node = element('div', '', full ? 'list-group-item p-3' : 'px-2 py-2 border-bottom');
        node.append(element('strong',item.title,item.read ? 'fw-normal' : 'fw-bold'),element('div',item.body,'small text-body-secondary text-break'));
        node.querySelector('div').style.whiteSpace='pre-line';
        node.id = (full ? 'notification-' : 'preview-') + item.id;
        if (!full) {
            const link = element('a','','dropdown-item text-wrap rounded');
            link.href = new URL('notifications.php#notification-'+item.id,base);
            link.append(node);
            return link;
        }
        node.className = 'notice-entry' + (item.read ? '' : ' is-unread');
        const icons = {followup:'calendar-event', lead:'briefcase', profile:'person', announcement:'megaphone', performance:'bar-chart', database:'database', calling_inventory:'database'};
        const glyph = element('span','','notice-icon');
        glyph.append(element('i','','bi bi-'+(icons[item.category] || 'bell')));
        glyph.setAttribute('aria-hidden','true');
        const details = element('details','','notice-details');
        details.open = expanded.has(item.id);
        const summary = element('summary','','notice-summary');
        const title = element('strong',item.title,'notice-title');
        summary.append(title, element('span',item.body,'notice-snippet'));
        if (!item.read) summary.append(element('span','Unread','notice-status'));
        if (item.urgent) summary.append(element('span','Urgent','text-danger small'));
        details.append(summary,element('div',item.body,'notice-message'));
        details.ontoggle = () => {
            if (details.open) expanded.add(item.id);
            else expanded.delete(item.id);
        };
        const stamp = element('small',item.created_at.replace(/:\d{2}$/, '')+' IST','notice-time');
        stamp.title = item.created_at+' IST';
        if (!byId(node.id)) node.classList.add('notice-enter');
        node.replaceChildren(glyph, details, stamp);
        const actions = element('div','','notice-actions');
        const destinations = {profile:'profile.php',performance:'modules/logs/Reports.php'};
        if (item.destination_lead) destinations[item.category] = 'modules/leads/'+(item.board==='login'?'lead_sheet':'sales_leads')+'.php?editor='+item.destination_lead;
        if (destinations[item.category]) actions.append(button('Open',async () => {if (await change('read',item.id)) location.assign(new URL(destinations[item.category],base));}));
        if (!item.read) actions.append(button('Mark read',()=>change('read',item.id)));
        if (item.urgent && !item.acknowledged) actions.append(button('Acknowledge',()=>change('ack',item.id)));
        else actions.append(button(item.archived?'Restore':'Archive',()=>change(item.archived?'restore':'archive',item.id)));
        node.append(actions);
        return node;
    }
    function alertUrgent(item) {
        if (modal && modal.dataset.noticeId !== String(item?.id)) {
            bootstrap.Modal.getInstance(modal)?.hide();
            return;
        }
        if (!item || modal || !window.bootstrap || document.hidden || document.querySelector('.modal.show, .modal.showing') || document.activeElement?.matches('input,select,textarea') || /lead_editor|calling/i.test(location.pathname)) return;
        modal=element('div','','modal fade');
        modal.tabIndex=-1;
        modal.dataset.noticeId=String(item.id);
        modal.innerHTML='<div class="modal-dialog modal-dialog-centered"><div class="modal-content"><div class="modal-header"><h2 class="modal-title h5"></h2></div><div class="modal-body"></div><div class="modal-footer"></div></div></div>';
        modal.querySelector('h2').textContent=item.title;
        modal.querySelector('.modal-body').textContent=item.body;
        document.body.append(modal);
        const instance=new bootstrap.Modal(modal,{backdrop:'static',keyboard:false});
        for (const [label,action] of [['Later','later'],['Acknowledge','ack']]) modal.querySelector('.modal-footer').append(button(label,async()=>{if (await change(action,item.id)) instance.hide();}));
        modal.addEventListener('hidden.bs.modal',()=>{instance.dispose();modal.remove();modal=null;},{once:true});
        instance.show();
    }
    async function refresh() {
        if (loading) {pending=true;return;}
        loading=true;
        try {
            const inbox=await request({});
            const badge=byId('noticeBadge');
            badge.textContent=inbox.unread>99?'99+':inbox.unread;
            badge.hidden=!inbox.unread;
            byId('noticePreview').replaceChildren(...inbox.items.slice(0,5).map(i=>row(i,false)));
            if (!inbox.items.length) byId('noticePreview').append(element('p','No notifications','small px-2'));
            if(page) {
                const view=byId('noticeView').value,category=byId('noticeCategory').value;
                const data=view||category||offset?await request({view,category,offset}):inbox;
                const lastOffset = Math.max(0, (Math.ceil(data.total / 25) - 1) * 25);
                if (!data.items.length && offset > lastOffset) {
                    offset = lastOffset;
                    pending = true;
                    return;
                }
                const fingerprint = JSON.stringify(data.items);
                if (renderedItems !== fingerprint) {
                    const list = byId('noticeList');
                    list.replaceChildren(...data.items.map(item => row(item, true)));
                    if (!data.items.length) list.append(element('p','No notifications in this view.','p-3 mb-0'));
                    renderedItems = fingerprint;
                }
                byId('noticeRange').textContent=data.items.length ? (offset+1)+'\u2013'+(offset+data.items.length)+' of '+data.total : '';
                byId('noticeReadAll').disabled=!inbox.unread;
                byId('noticePrevious').disabled=!offset;
                byId('noticeNext').disabled=offset+25>=data.total;
            }
            alertUrgent(inbox.urgent);
        } catch {
            byId('noticeBadge').hidden = true;
            byId('noticePreview').textContent = 'Notifications unavailable';
            if (page) {
                renderedItems = null;
                byId('noticeList').textContent = 'Unable to load notifications.';
                byId('noticeRange').textContent = '';
                for (const id of ['noticeReadAll','noticePrevious','noticeNext']) byId(id).disabled = true;
            }
        }
        finally {loading=false;if(pending){pending=false;refresh();}}
    }
    if(page) {
        for(const id of ['noticeView','noticeCategory']) byId(id).onchange=()=>{offset=0;refresh();};
        byId('noticeReadAll').onclick=()=>change('read_all',0);
        byId('noticePrevious').onclick=()=>{offset=Math.max(0,offset-25);refresh();};
        byId('noticeNext').onclick=()=>{offset+=25;refresh();};
    }
    refresh();
    document.addEventListener('visibilitychange',()=>{if(!document.hidden) refresh();});
    setInterval(()=>{if(!document.hidden)refresh();},60000);
})();
