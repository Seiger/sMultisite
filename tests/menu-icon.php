<?php

// The manager menu entry draws a Tabler icon (the 3.6 manager ships no Font Awesome), keeping Font Awesome without svg().
$plugin = (string) file_get_contents(dirname(__DIR__) . '/plugins/sMultisitePlugin.php');
$menu = substr($plugin, (int) strpos($plugin, "Event::listen('evolution.OnManagerMenuPrerender'"));
$checks = 0;

foreach (["svg('tabler-world-www'", "function_exists('svg')", "__('sMultisite::global.icon')"] as $needle) {
    if (!str_contains($menu, $needle)) {
        fwrite(STDERR, "Menu entry is missing {$needle}\n");
        exit(1);
    }
    $checks++;
}

echo "Passed {$checks} menu icon checks.\n";
