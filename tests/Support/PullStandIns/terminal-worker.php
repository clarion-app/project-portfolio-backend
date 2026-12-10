<?php

/*
 * A queue worker of its own, as a person starts one from a shell: the same
 * package application the tests boot (testbench, this package's providers),
 * started by a test under a pseudo-terminal (`script`), so the process has a
 * controlling terminal. It takes at most one job off the database queue and
 * exits.
 *
 * Arguments: the package directory, a JSON file of configuration values
 * (key => value, set after the application is created: the database file
 * the test shares with it, the queue, the node id, the pull settings), and
 * a file to write whether this worker could open /dev/tty.
 */

[, $root, $configFile, $ttyFile] = $argv;

require $root.'/vendor/autoload.php';

$tty = @fopen('/dev/tty', 'r');
file_put_contents($ttyFile, $tty === false ? "worker tty: none\n" : "worker tty: open\n");
if ($tty !== false) {
    fclose($tty);
}

// The host application's base controller, as the test application declares it.
if (!class_exists('App\Http\Controllers\Controller')) {
    eval('namespace App\Http\Controllers { class Controller { } }');
}

$config = json_decode((string) file_get_contents($configFile), true, 512, JSON_THROW_ON_ERROR);

$app = \Orchestra\Testbench\Foundation\Application::create(
    basePath: null,
    options: ['extra' => [
        'providers'     => [
            \ClarionApp\LlmClient\LlmClientServiceProvider::class,
            \ClarionApp\ProjectPortfolio\ProjectPortfolioServiceProvider::class,
        ],
        'dont-discover' => ['*'],
    ]],
);

foreach ($config as $key => $value) {
    $app['config']->set($key, $value);
}
$app['db']->purge();
// The node's chain service is not used by a pull; the test application
// binds the same do-nothing stand-in.
$app->singleton('multichain', static fn () => new class {
    public function __call($method, $arguments)
    {
        return null;
    }
});

$kernel = $app->make(\Illuminate\Contracts\Console\Kernel::class);
$exit = $kernel->call('queue:work', [
    'connection' => 'database',
    '--once'     => true,
    '--sleep'    => 0,
    '--queue'    => (string) ($config['project-portfolio']['queue'] ?? 'default'),
]);
echo $kernel->output();

exit($exit);
