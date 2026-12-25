<?php

declare(strict_types=1);

namespace Unish;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\ErrorHandler\DebugClassLoader;

/**
 * Drush's classes must not trigger deprecations in the tests of other projects.
 *
 * Drupal's PHPUnit setup loads classes through DebugClassLoader, which reports
 * for example a method that lacks the return type its interface documents.
 *
 * @see https://github.com/drush-ops/drush/issues/6727
 */
#[CoversNothing]
#[Group('base')]
class ClassDeprecationTest extends TestCase
{
    // DebugClassLoader replaces the autoloaders of the process it runs in.
    #[RunInSeparateProcess]
    public function testClassesTriggerNoDeprecations(): void
    {
        $classes = $this->findClasses();
        $this->assertNotEmpty($classes);

        $deprecations = [];
        set_error_handler(static function (int $type, string $message) use (&$deprecations): bool {
            $deprecations[] = $message;
            return true;
        }, E_USER_DEPRECATED);
        DebugClassLoader::enable();
        try {
            foreach ($classes as $class) {
                $this->assertTrue(class_exists($class) || interface_exists($class) || trait_exists($class), "$class does not load.");
            }
            // Covers classes that were loaded before DebugClassLoader was enabled.
            DebugClassLoader::checkClasses();
        } finally {
            DebugClassLoader::disable();
            restore_error_handler();
        }

        // Loading Drush's classes also loads classes of its dependencies, whose
        // deprecations are not Drush's to fix.
        $own = array_filter($deprecations, static function (string $message) use ($classes): bool {
            foreach ($classes as $class) {
                if (preg_match('/"' . preg_quote($class, '/') . '(::|")/', $message)) {
                    return true;
                }
            }
            return false;
        });
        $this->assertSame([], array_values(array_unique($own)));
    }

    /**
     * Lists the classes, interfaces, traits and enums that Drush ships.
     *
     * @return list<string>
     */
    private function findClasses(): array
    {
        $classes = [];
        foreach (['src', 'src-drupal-compatibility'] as $directory) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 2) . "/$directory", \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }
                $code = file_get_contents($file->getPathname());
                $name = $file->getBasename('.php');
                if (preg_match('/^namespace (.+);/m', $code, $namespace) && preg_match("/^(?:(?:final|abstract|readonly) )*(?:class|interface|trait|enum) $name\\b/m", $code)) {
                    $classes[] = "$namespace[1]\\$name";
                }
            }
        }
        return $classes;
    }
}
