<?php
define('IN_MYBB', 1);
set_error_handler(function ($severity, $message) { throw new RuntimeException($message); });

// Match templates::get() escaping and global.php's evaluation in the caller's scope.
function template_code($source)
{
    $source = str_replace("\\'", "'", addslashes($source));
    return 'return "' . $source . '";';
}

function render_template($source)
{
    $stylesheets = '<link rel="stylesheet" href="theme.css">';
    return eval(template_code($source));
}

// NO_PLUGINS skips registration. A top-level require still evaluates both markers.
$header = template_code('{$social_meta_tags}{$stylesheets}{$tab_sub_menu_assets}');
$stylesheets = '<link rel="stylesheet" href="theme.css">';
$missing = array();
set_error_handler(function ($severity, $message) use (&$missing) {
    if (!preg_match('/^Undefined variable:? \\$?(\\w+)$/', $message, $match)) {
        throw new RuntimeException($message);
    }
    $missing[] = $match[1];
});
eval($header);
restore_error_handler();
if ($missing !== array('social_meta_tags', 'tab_sub_menu_assets')) {
    throw new RuntimeException('Expected both CLI warnings from one header');
}

$social_meta_tags = $tab_sub_menu_assets = '';
if (eval($header) !== $stylesheets) {
    throw new RuntimeException('CLI defaults changed the theme output');
}
unset($social_meta_tags, $tab_sub_menu_assets);

class ScopeTestPlugins
{
    public $hooks = array();
    public function add_hook($hook, $callback) { $this->hooks[$hook] = $callback; }
}

function htmlspecialchars_uni($value)
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

$plugins = new ScopeTestPlugins();
require __DIR__ . '/../Upload/inc/plugins/social_meta_tags.php';
$mybb = (object) array('settings' => array('bbname' => 'Test Board', 'bburl' => 'https://example.org'));
$marker = '{$social_meta_tags}';
$templates = (object) array('cache' => array('headerinclude' => $marker, 'index' => $marker));
$plugins->hooks['global_intermediate']();
foreach ($templates->cache as $source) {
    if (render_template($source) !== '') {
        throw new RuntimeException('Missing output fallback');
    }
}

// Normal MyBB order: build, preload, prepare cached templates, render, inject fallback.
$plugins->hooks['global_start']();
$templates->cache = array('headerinclude' => $marker . '{$stylesheets}', 'index' => $marker);
$plugins->hooks['global_intermediate']();
$headerinclude = render_template($templates->cache['headerinclude']);
if ($headerinclude !== $social_meta_tags . $stylesheets) {
    throw new RuntimeException('Header missing metadata before runtime fallback');
}
$plugins->hooks['global_end']();
if ($headerinclude !== $social_meta_tags . $stylesheets
    || render_template($templates->cache['index']) !== $social_meta_tags
    || strpos($headerinclude, 'property="og:title" content="Test Board"') === false
    || strpos($headerinclude, 'name="twitter:card"') === false) {
    throw new RuntimeException('Scoped output lost or duplicated');
}

// An on-demand fetch or replacement after the hook leaves a raw marker.
foreach (array(array(), array('headerinclude' => $marker)) as $cache) {
    $templates = (object) array('cache' => $cache);
    $plugins->hooks['global_intermediate']();
    $templates->cache['headerinclude'] = $marker;
    try {
        render_template($templates->cache['headerinclude']);
        throw new RuntimeException('Expected a warning for the raw marker');
    } catch (RuntimeException $error) {
        if (!preg_match('/^Undefined variable:? \\$?social_meta_tags$/', $error->getMessage())) {
            throw $error;
        }
    }
    social_meta_tags_prepare_template_scope();
    if (render_template($templates->cache['headerinclude']) !== $social_meta_tags) {
        throw new RuntimeException('Late template preparation lost metadata');
    }
}
echo "PASS CLI defaults, scoped metadata, empty output and late templates\n";
