<?php
# Adds "Request Recorder" and "Owner Song Picker" under Content Setup.
$menuEntries = Array(
	Array(
		'text' => 'Request Recorder',
		'type' => 'content',
		'page' => 'recorder.php',
		'wrap' => 1
	),
	Array(
		'text' => 'Owner Song Picker',
		'type' => 'content',
		'page' => 'picker.php',
		'wrap' => 0
	)
);

foreach ($menuEntries as $entry)
{
	if ($entry['type'] != $menu)
		continue;
	$nopage = '';
	if (isset($entry['wrap']) && ($entry['wrap'] == 0))
		$nopage = '&nopage=1';
	printf("<li><a href='plugin.php?plugin=%s&page=%s%s'>%s</a></li>\n",
		$plugin, $entry['page'], $nopage, $entry['text']);
}
?>
