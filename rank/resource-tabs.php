<nav class="tool-tabs" aria-label="線上資源">
    <a class="tool-tab<?= $resourceTab === 'sites' ? ' active' : '' ?>" href="./?view=site-resources" <?= $resourceTab === 'sites' ? 'aria-current="page"' : '' ?>>網站連結</a>
    <a class="tool-tab<?= $resourceTab === 'downloads' ? ' active' : '' ?>" href="./?view=site-resources&amp;tab=downloads" <?= $resourceTab === 'downloads' ? 'aria-current="page"' : '' ?>>程式下載</a>
</nav>
