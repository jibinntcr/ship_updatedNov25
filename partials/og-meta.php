<?php
$og_host = !empty($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : 'shiptech.cusat.ac.in';
$og_scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'https';
$og_base = $og_scheme . '://' . $og_host;
$og_req_path = !empty($_SERVER['REQUEST_URI']) ? strtok($_SERVER['REQUEST_URI'], '?') : '/';
?>
    <!-- Open Graph / WhatsApp / Social Link Preview Meta Tags -->
    <meta name="theme-color" content="#071a38">
    <meta property="og:type" content="website">
    <meta property="og:site_name" content="Department of Ship Technology, CUSAT">
    <meta property="og:title" content="Department of Ship Technology | CUSAT">
    <meta property="og:description" content="Pioneer in Naval Architecture &amp; Ship Building education since 1975 — Cochin University of Science and Technology (CUSAT). B.Tech, M.Tech (CASAD) &amp; Ph.D. programmes with 100% placement record.">
    <meta property="og:url" content="<?php echo htmlspecialchars($og_base . $og_req_path, ENT_QUOTES, 'UTF-8'); ?>">
    <meta property="og:image" content="<?php echo htmlspecialchars($og_base . '/img/og-preview.jpg?v=2', ENT_QUOTES, 'UTF-8'); ?>">
    <meta property="og:image:secure_url" content="<?php echo htmlspecialchars($og_base . '/img/og-preview.jpg?v=2', ENT_QUOTES, 'UTF-8'); ?>">
    <meta property="og:image:type" content="image/jpeg">
    <meta property="og:image:width" content="1200">
    <meta property="og:image:height" content="630">
    <meta property="og:image:alt" content="Department of Ship Technology, CUSAT — Naval Architecture &amp; Ship Building">
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:title" content="Department of Ship Technology | CUSAT">
    <meta name="twitter:description" content="Pioneer in Naval Architecture &amp; Ship Building education since 1975 at CUSAT, Kochi. B.Tech, M.Tech (CASAD) &amp; Ph.D. programmes.">
    <meta name="twitter:image" content="<?php echo htmlspecialchars($og_base . '/img/og-preview.jpg?v=2', ENT_QUOTES, 'UTF-8'); ?>">
