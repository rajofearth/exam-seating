<?php
declare(strict_types=1);

require_once __DIR__ . '/src/data.php';
require_once __DIR__ . '/src/allocator.php';
require_once __DIR__ . '/src/state.php';
require_once __DIR__ . '/src/views.php';

ensureSession();
header('X-Content-Type-Options: nosniff');
$state = &getAppState();
$hallsMaster = loadSavedHalls();
$ctx = deriveViewContext($state, $hallsMaster);
?>
<!doctype html>
<html lang="en">
  <head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Deogiri College Exam Seating</title>
    <link rel="preconnect" href="https://fonts.googleapis.com" />
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
    <link
      href="https://fonts.googleapis.com/css2?family=Inter:opsz,wght@14..32,400;14..32,500;14..32,600;14..32,700&display=swap"
      rel="stylesheet"
    />
    <link rel="stylesheet" href="assets/style.css" />
  </head>
  <body>
    <input type="file" id="pdf-upload-input" accept=".pdf" multiple hidden />
    <input type="file" id="jumbo-upload-input" accept=".xlsx,.xls,.pdf" multiple hidden />

    <div class="print-root app-shell">
      <div id="header-slot"><?= renderHeaderHtml($state, $ctx) ?></div>

      <div class="print-body app-body">
        <aside class="no-print rail" id="rail-slot"><?= renderRailHtml($state, $ctx) ?></aside>
        <main class="print-main viewport" id="viewport-slot"><?= renderViewportHtml($state, $ctx) ?></main>
      </div>

      <div id="modal-slot"><?= renderModalHtml($state, $hallsMaster) ?></div>
    </div>

    <script src="assets/app.js"></script>
  </body>
</html>
