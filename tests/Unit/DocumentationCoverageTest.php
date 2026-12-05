<?php

declare(strict_types=1);

namespace HeliomarPM\DbPHP\Tests\Unit;

use HeliomarPM\DbPHP\DB;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

class DocumentationCoverageTest extends TestCase
{
    public function testAllPublicMethodsHaveCompletePhpDocAndExample(): void
    {
        $reflection = new ReflectionClass(DB::class);
        $methods = $reflection->getMethods(ReflectionMethod::IS_PUBLIC);

        $this->assertNotEmpty($methods);

        foreach ($methods as $method) {
            $name = $method->getName();
            $doc = $method->getDocComment();

            $this->assertNotFalse($doc, "O método público {$name}() deve possuir PHPDoc.");
            $this->assertStringContainsString('```php', $doc, "O PHPDoc de {$name}() deve conter um exemplo ```php.");

            if ($method->getNumberOfParameters() > 0) {
                $this->assertStringContainsString('@param', $doc, "O PHPDoc de {$name}() deve documentar @param.");
            }

            if ($name !== '__construct') {
                $this->assertStringContainsString('@return', $doc, "O PHPDoc de {$name}() deve documentar @return.");
            }
        }
    }

    public function testAllPublicMethodsAreDocumentedInReadme(): void
    {
        $readmePath = dirname(__DIR__, 2) . '/README.md';
        $this->assertFileExists($readmePath);

        $readme = (string)file_get_contents($readmePath);
        $reflection = new ReflectionClass(DB::class);

        foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            $name = $method->getName();
            if ($name === '__construct') {
                // truncate the $readme to only check for the constructor example
                $readme = substr($readme, 0, strpos($readme, 'new DB(') + strlen('new DB('));
                $this->assertStringContainsString('new DB()', $readme, 'O README.md deve conter exemplo de new DB().');
                continue;
            }

            $this->assertMatchesRegularExpression(
                '/\b' . preg_quote($name, '/') . '\s*\(/',
                $readme,
                "O método público {$name}() deve estar documentado com exemplo no README.md."
            );
        }
    }
}
