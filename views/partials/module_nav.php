<?php
/**
 * Shared module navigation renderer (UI Design System V2, TASK-02).
 *
 * One renderer for the whole site: the global layout feeds it the current
 * business area's entries (same source as the sidebar), so structure, spacing
 * and current-page highlighting cannot drift between modules. It adds no
 * authorization: an item filtered out by its plugin never reaches here, and
 * the server still enforces every route's permissions.
 *
 * Expected variables:
 *   $navItems      list of ['page' => string, 'label' => string] in display order
 *   $navCurrent    the ?page= value of the current view (one match at most)
 *   $navLabel      aria-label for the <nav> landmark
 *   $navGroupLabel optional business-area name shown ahead of the entries
 *   $navGroupKey   optional business-area key, exposed as data-nav-group
 *   $escape        the standard escaping callable
 */
$navItems = is_array($navItems ?? null) ? $navItems : [];
$navCurrent = (string) ($navCurrent ?? '');
$navLabel = (string) ($navLabel ?? '模块导航');
$navGroupLabel = (string) ($navGroupLabel ?? '');
$navGroupKey = (string) ($navGroupKey ?? '');
?>
<nav class="module-nav" aria-label="<?= $escape($navLabel) ?>"<?= $navGroupKey !== '' ? ' data-nav-group="' . $escape($navGroupKey) . '"' : '' ?>>
<?php if ($navGroupLabel !== ''): ?>
    <span class="module-nav-area"><?= $escape($navGroupLabel) ?></span>
<?php endif; ?>
<?php foreach ($navItems as $navItem): ?>
    <?php if (($navItem['page'] ?? '') === $navCurrent): ?>
    <a class="button button-primary" href="?page=<?= $escape($navItem['page']) ?>" aria-current="page"><?= $escape($navItem['label']) ?></a>
    <?php else: ?>
    <a class="button button-secondary" href="?page=<?= $escape($navItem['page']) ?>"><?= $escape($navItem['label']) ?></a>
    <?php endif; ?>
<?php endforeach; ?>
</nav>
