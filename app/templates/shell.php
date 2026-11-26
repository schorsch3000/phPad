<?php
/** @var array{js: string, css: string} $assets */
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="light dark">
<title>phPad</title>
<link rel="icon" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 32 32'%3E%3Crect width='32' height='32' rx='7' fill='%2318181b'/%3E%3Cpath d='M10 8h8a6 6 0 0 1 0 12h-4v4h-4z' fill='%23fff'/%3E%3C/svg%3E">
<link rel="stylesheet" href="<?= htmlspecialchars($assets['css'], ENT_QUOTES) ?>">
<script type="module" src="<?= htmlspecialchars($assets['js'], ENT_QUOTES) ?>"></script>
</head>
<body>
<div id="app"></div>
<noscript>phPad needs JavaScript.</noscript>
</body>
</html>
