<?php
declare(strict_types=1);

// Deployment bridge: the web application lives in web/, but Vercel only
// builds functions from the project's api/ directory. Once the Vercel project's
// Root Directory is set to web, this shim and the root vercel.json are unused.
require __DIR__ . '/../web/api/index.php';
