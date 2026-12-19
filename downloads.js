'use strict';
function renderResources(groups) {
    const output = document.createDocumentFragment();
    function add(parent,tag,text='') {
        const el = document.createElement(tag);
        el.textContent = text;
        parent.append(el);
        return el;
    }
    function link(parent,title,url) {
        const anchor = add(parent,'a',title);
        anchor.href = url;
        if (url.startsWith('/program/0/') || url.startsWith('/download-file.php?id=')) {
            anchor.download = '';
        } else {
            anchor.target = '_blank';
            anchor.rel = 'noopener noreferrer';
        }
    }
    for (const group of groups) {
        const section = add(output,'section');
        const title = add(section,'h2',group.title);
        title.id = group.key;
        section.setAttribute('aria-labelledby',title.id);
        if (group.intro) add(section,'p',group.intro);
        const table = add(section,'table');
        table.setAttribute('aria-labelledby',title.id);
        table.className = 'rank';
        const head = table.createTHead().insertRow();
        for (const title of ['名稱','語言／版本','介紹']) add(head,'th',title);
        const body = table.createTBody();
        for (const item of group.items) {
            const row = body.insertRow();
            link(row.insertCell(),item.name,item.url);
            const version = row.insertCell();
            version.className = 'text-center';
            version.textContent = item.version;
            const summary = row.insertCell();
            summary.style.whiteSpace = 'pre-line';
            if (item.html) summary.innerHTML = item.summary; // Sanitized by validateResourcePage
            else summary.textContent = item.summary;
            if (item.extraUrl) {
                summary.append(' ');
                link(summary,item.extra,item.extraUrl);
            }
        }
    }
    const main = document.getElementById('resources');
    main.replaceChildren(output);
    if (location.hash) document.getElementById(location.hash.slice(1))?.scrollIntoView();
}
fetch('/api/site-content.php?kind=resources',{cache:'no-store'}).then(response=>{
    if (!response.ok) throw new Error('Resource list unavailable');
    return response.json();
}).then(data=>renderResources(data.groups)).catch(()=>{
    document.getElementById('resources').textContent='線上資源載入失敗，請重新整理。';
});
