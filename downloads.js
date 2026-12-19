'use strict';
function renderDownloads(page) {
    const output = document.createDocumentFragment();
    function add(parent, tag, value = '', url = '') {
        const el = document.createElement(tag);
        el.textContent = value;
        if (url) el.href = url;
        if (value.includes('\n')) el.style.whiteSpace = 'pre-line';
        parent.append(el);
        return el;
    }
    if (page.intro) add(output,'p',page.intro);
    for (const group of page.groups) {
        add(output,'h2',group.title);
        if (group.intro) add(output,'p',group.intro);
        const table = add(output,'table');
        table.className = 'rank';
        if (!group.grid) {
            const head = table.createTHead().insertRow();
            for (const title of ['名稱','版本','簡介','說明']) add(head,'th',title);
        }
        const body = table.createTBody();
        let row;
        group.items.forEach((item,i) => {
            if (!group.grid || i % 4 === 0) row = body.insertRow();
            add(row.insertCell(),'a',item.name,item.url);
            if (group.grid) return;
            const version = row.insertCell();
            version.className = 'text-center';
            version.textContent = item.version;
            const summary = row.insertCell();
            add(summary,'span',item.summary);
            if (item.extraUrl) {
                summary.append(' ');
                add(summary,'a',item.extra,item.extraUrl);
            }
            add(row.insertCell(),item.noteUrl ? 'a' : 'span',item.note || (item.noteUrl ? '說明' : ''),item.noteUrl);
        });
        if (group.grid && row) while (row.cells.length < 4) row.insertCell();
    }
    if (page.footer) add(output,'p',page.footer);
    document.getElementById('downloads').replaceChildren(output);
}
fetch('/downloads.php').then(response => {
    if (!response.ok) throw new Error('Download page unavailable');
    return response.json();
}).then(renderDownloads).catch(() => {
    document.getElementById('downloads').textContent = '下載資料載入失敗，請重新整理。';
});
