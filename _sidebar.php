<?php
/* ARCHION Staff (Site Engineer) sidebar. Reuses the admin sidebar's icons and CSS. */
require_once __DIR__ . '/../admin/_sidebar.php';

function staff_sidebar_render(array $user, array $cnt = []): void
{
    $h = 'admin_sidebar_h';
    $nav = [
        'Overview' => [['Dashboard', 'dashboard', 'dashboard.php', '']],
        'My project' => [
            ['My project', 'projects', 'projects.php', ''],
            ['Schedules', 'badge', 'schedules.php', ''],
            ['Workers', 'workers', 'workers.php', ''],
        ],
        'Field work' => [
            ['Daily reports', 'progress', 'progress.php', 'progress'],
            ['Material requests', 'requests', 'materials.php', 'materials'],
            ['Materials & consumption', 'materials', 'stock.php', ''],
            ['Equipment', 'equipment', 'equipment.php', 'equipment'],
            ['Expenses', 'expenses', 'expenses.php', 'expenses'],
        ],
    ];
    $page = basename($_SERVER['SCRIPT_NAME']);
    $page = ['project_details.php' => 'projects.php'][$page] ?? $page;
    $name = (string)($user['name'] ?? 'Site Engineer');
    echo '<aside class="side" id="side" aria-label="Main navigation"><i class="shape"></i><a class="logo" href="dashboard.php"><b>A</b>ARCHION</a><nav>';
    foreach ($nav as $group => $items) {
        echo '<div class="nav-group" style="margin-bottom:14px"><h3>' . $h($group) . '</h3>';
        foreach ($items as [$label, $icon, $href, $key]) {
            $n = (int)($cnt[$key] ?? 0);
            $body = admin_sidebar_ico($icon) . $h($label) . ($n ? "<span class=\"bd\">$n</span>" : '');
            if (is_file(__DIR__ . '/' . $href)) {
                echo '<a class="nav-item' . ($page === $href ? ' on' : '') . "\" href=\"$href\">$body</a>";
            } else {
                echo "<span class=\"nav-item soon\" title=\"This page is not built yet\">$body</span>";
            }
        }
        echo '</div>';
    }
    echo '</nav><div class="side-foot"><div class="who"><div class="avatar">' . $h(admin_sidebar_initials($name)) . '</div><div style="min-width:0"><strong>' . $h($name) . '</strong><small>Site Engineer</small></div></div>';
    echo '<a class="btn ghost" href="../logout.php">' . admin_sidebar_ico('logout') . 'Log out</a></div></aside><div class="scrim" id="scrim"></div>';
    echo "<script>(()=>{const s=document.getElementById('side'),c=document.getElementById('scrim');const t=o=>{s.classList.toggle('open',o);c.classList.toggle('on',o)};document.addEventListener('click',e=>{if(e.target.closest('#menuBtn'))t(true);if(e.target===c)t(false)});document.addEventListener('keydown',e=>{if(e.key==='Escape')t(false)})})();</script>";
}