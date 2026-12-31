<?php

declare(strict_types=1);

$packageAutoload = dirname(__DIR__).'/vendor/autoload.php';
if (is_file($packageAutoload)) {
    require $packageAutoload;
}

use Pam\Native\Cli\Project\Project;
use Pam\Native\LiveActivities\LiveActivityContent;

$roots = [
    'Pam\\Native\\LiveActivities\\' => dirname(__DIR__).'/src/',
    'Pam\\Native\\' => dirname(__DIR__, 2).'/../pam-native/packages/native/src/',
];
spl_autoload_register(static function (string $class) use ($roots): void {
    foreach ($roots as $prefix => $root) {
        if (str_starts_with($class, $prefix)) {
            $file = $root.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
            if (is_file($file)) {
                require $file;
            }

            return;
        }
    }
});

$tests = [];
$test = static function (string $name, Closure $callback) use (&$tests): void { $tests[$name] = $callback; };
$expect = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

$test('live content is validated', static function () use ($expect): void {
    try {
        new LiveActivityContent('', progress: NAN);
    } catch (InvalidArgumentException) {
        return;
    }
    $expect(false, 'empty content with a NaN progress must be rejected');
});

/** @return array<string, string> top-level keys of a property list and their value element */
$plist = static function (string $path) use ($expect): array {
    $document = new DOMDocument();
    $expect($document->load($path, LIBXML_NONET) === true, basename($path).' is a property list');
    $values = [];
    $key = null;
    foreach ($document->getElementsByTagName('dict')->item(0)?->childNodes ?? [] as $node) {
        if ($node instanceof DOMElement) {
            $node->tagName === 'key' ? $key = $node->textContent : $values[(string) $key] = $node->tagName;
        }
    }

    return $values;
};

// push-in/pam-team#741 (A7 of #735): every app with the plugin declared
// NSSupportsLiveActivitiesFrequentUpdates, which App Review expects only from
// apps that need it (sports scores, rides). It is now an option.
$test('frequent updates are an option, off by default', static function () use ($expect, $plist): void {
    $root = dirname(__DIR__);
    $descriptor = json_decode((string) file_get_contents($root.'/pam-native.plugin.json'), true, flags: JSON_THROW_ON_ERROR);
    $expect(version_compare($descriptor['pamNative']['minimum'], '1.57.0', '>='), 'plugin options need PAM Native 1.57.0');
    $expect($plist($root.'/'.$descriptor['ios']['infoPlist']) === ['NSSupportsLiveActivities' => 'true'], 'every app gets only NSSupportsLiveActivities');
    $option = $descriptor['options']['flags']['frequentUpdates'] ?? null;
    $expect(($descriptor['options']['configKey'] ?? null) === 'liveActivities' && is_array($option), 'the plugin declares plugins.liveActivities.frequentUpdates');
    $expect($plist($root.'/'.$option['ios']['infoPlist']) === ['NSSupportsLiveActivitiesFrequentUpdates' => 'true'], 'the option adds only NSSupportsLiveActivitiesFrequentUpdates');
    $expect(!isset($option['android']), 'Android has nothing to opt into');
});

$core = dirname(__DIR__).'/vendor/pushinbr/pam-native';
$test('PAM Native accepts the option and turns it on only when the app asks', static function () use ($expect, $core): void {
        $expect(is_file($core.'/packages/native/cli/bootstrap.php'), 'run composer update: this test loads the PAM Native CLI from vendor/');
        require_once $core.'/packages/native/cli/bootstrap.php';
        $root = dirname(__DIR__);
        $app = sys_get_temp_dir().'/pam-live-activities-'.getmypid().'-'.hrtime(true);
        mkdir($app.'/vendor/composer', 0700, true);
        mkdir($app.'/vendor/plugin', 0700);
        try {
            $files = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
                new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
                static fn (SplFileInfo $file): bool => !in_array($file->getFilename(), ['.git', 'vendor', 'build', '.gradle', '.pam-native'], true),
            ), RecursiveIteratorIterator::SELF_FIRST);
            foreach ($files as $file) {
                $target = $app.'/vendor/plugin/'.substr($file->getPathname(), strlen($root) + 1);
                $file->isDir() ? mkdir($target, 0700, true) : copy($file->getPathname(), $target);
            }
            $installed = json_decode((string) file_get_contents($root.'/vendor/composer/installed.json'), true, flags: JSON_THROW_ON_ERROR);
            $coreVersion = array_values(array_filter($installed['packages'], static fn (array $package): bool => $package['name'] === 'pushinbr/pam-native'))[0]['version'];
            file_put_contents($app.'/index.php', "<?php\n");
            file_put_contents($app.'/vendor/autoload.php', "<?php\n");
            file_put_contents($app.'/vendor/composer/installed.json', json_encode(['packages' => [
                ['name' => 'pushinbr/pam-native', 'version' => $coreVersion],
                ['name' => 'pushinbr/pam-native-live-activities', 'version' => '0.3.0', 'install-path' => '../plugin', 'extra' => ['pam-native' => ['plugin' => 'pam-native.plugin.json']]],
            ]], JSON_UNESCAPED_SLASHES));
            $enabled = static function (string $plugins) use ($app): array {
                file_put_contents($app.'/pam-native.json', '{"version":1,"applicationId":"app.pam.live","name":"Live","entry":"index.php","ios":{"minimumVersion":"16.2"},"plugins":'.$plugins.'}');
                $project = Project::load($app);
                $plugin = array_values(array_filter($project->plugins, static fn ($plugin): bool => $plugin->package === 'pushinbr/pam-native-live-activities'))[0];

                return array_map(static fn (string $flag): string => $flag.'='.$plugin->option($flag)['info_plist'], $plugin->enabledOptions($project->manifest));
            };
            $expect($enabled('{}') === [] && $enabled('{"liveActivities":{"frequentUpdates":false}}') === [], 'an app that sets nothing, or false, gets no frequent updates');
            $expect($enabled('{"liveActivities":{"frequentUpdates":true}}') === ['frequentUpdates=ios/frequentUpdates/Info.plist'], 'frequentUpdates: true merges the option Info.plist');
            $rejected = null;
            try {
                $enabled('{"liveActivities":{"frequentUpdate":true}}');
            } catch (Throwable $error) {
                $rejected = $error->getMessage();
            }
            $expect($rejected !== null && str_contains($rejected, 'frequentUpdate'), 'a misspelt flag is an error, not a silent off');
        } finally {
            $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($app, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($entries as $entry) {
                $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            }
            rmdir($app);
        }
});

$test('start(), update() and end() complete with the platform message when they fail', static function () use ($expect): void {
    // the failure is the platform's message, not a wire map; App::onError() sees
    // what a callback throws (the render after a dispatch fails here only
    // because this script boots no app)
    $errors = [];
    $listener = Pam\Native\App::onError(static function (mixed $error) use (&$errors): void {
        if (!$error instanceof LogicException || $error->getMessage() !== 'Pam Native has not been booted.') {
            $errors[] = $error;
        }
    });
    $activities = new Pam\Native\LiveActivities\LiveActivities();
    $content = new LiveActivityContent('Order #42');
    $calls = [
        static fn (Closure $complete): int => $activities->start('order', $content, $complete),
        static fn (Closure $complete): int => $activities->update('activity-1', $content, $complete),
        static fn (Closure $complete): int => $activities->end('activity-1', $content, $complete),
    ];
    foreach ($calls as $call) {
        $answers = [];
        $request = $call(static function (?string $identifier, ?string $error) use (&$answers): void {
            $answers[] = [$identifier, $error];
        });
        Pam\Native\Internal\Runtime::dispatchModuleResult($request, Pam\Native\ModuleResultStatus::Failure->value, 'Live Activities are disabled.');
        $expect($answers === [[null, 'Live Activities are disabled.']], 'a failure must complete once with the message: '.json_encode($answers));

        $answers = [];
        $request = $call(static function (?string $identifier, ?string $error) use (&$answers): void {
            $answers[] = [$identifier, $error];
        });
        Pam\Native\Internal\Runtime::dispatchModuleResult($request, Pam\Native\ModuleResultStatus::Success->value, Pam\Native\Internal\Wire::map(['identifier' => 'activity-1']));
        $expect($answers === [['activity-1', null]], 'a success must complete with the identifier: '.json_encode($answers));
    }
    Pam\Native\App::offError($listener);
    $expect($errors === [], 'a failed call must not reach App::onError()');
});

$failures = 0;
foreach ($tests as $name => $callback) {
    try {
        $callback();
        echo "PASS {$name}\n";
    } catch (Throwable $error) {
        ++$failures;
        fwrite(STDERR, "FAIL {$name}: {$error->getMessage()}\n");
    }
}
echo count($tests)." tests, {$failures} failures\n";
exit($failures === 0 ? 0 : 1);
