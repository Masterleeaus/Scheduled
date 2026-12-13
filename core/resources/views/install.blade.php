<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex">
  <title>Scheduled is not installed yet</title>
  <style>
    body { font-family: system-ui, sans-serif; max-width: 40rem; margin: 4rem auto; padding: 0 1rem; line-height: 1.5; color: #222; }
    code { background: #f2f2f2; padding: .1rem .3rem; border-radius: 3px; }
    pre { background: #f2f2f2; padding: .75rem; border-radius: 4px; overflow-x: auto; }
  </style>
</head>
<body>
  <h1>Scheduled is not installed yet</h1>
  <p>This site is set up from the server's command line. With the PostgreSQL settings in <code>core/.env</code>, run these from the <code>core</code> folder:</p>
  <pre>php artisan scheduled:install
php artisan scheduled:create-admin &lt;username&gt; &lt;email&gt;</pre>
  <p>The first command creates the tables and loads the site content. The second creates the administrator who signs in at <code>/admin</code>. Then reload this page.</p>
</body>
</html>
