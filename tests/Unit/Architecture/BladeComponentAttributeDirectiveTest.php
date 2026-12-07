<?php

namespace Tests\Unit\Architecture;

use Illuminate\Support\Facades\Blade;
use Illuminate\View\Compilers\BladeCompiler;
use ReflectionClass;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * Blade compiles `{{ }}` echoes inside the attributes of a component tag such as
 * `<x-ui.button ...>`, but not directives. There, `@js(...)` or `@error(...) ... @enderror`
 * reaches the browser as literal text: Alpine throws on the handler and ARIA attributes point
 * at ids that do not exist. Inside component attributes, echo the value instead, e.g.
 * `@click="save({{ \Illuminate\Support\Js::from($value) }})"`.
 */
class BladeComponentAttributeDirectiveTest extends TestCase
{
    public function test_no_blade_directive_survives_view_compilation(): void
    {
        $pattern = '/(?<![\w@])@('.implode('|', array_map(
            static fn (string $name): string => preg_quote($name, '/'),
            $this->directiveNames(),
        )).')\b/';

        $offenders = [];
        foreach ((new Finder)->files()->in(resource_path('views'))->name('*.blade.php')->sortByName() as $file) {
            if (preg_match_all($pattern, Blade::compileString($file->getContents()), $matches)) {
                $offenders[] = str_replace('\\', '/', $file->getRelativePathname()).': @'.implode(', @', array_unique($matches[1]));
            }
        }

        $this->assertSame([], $offenders, 'These views output raw Blade directives, usually from a directive inside a <x-...> component attribute. Use {{ \Illuminate\Support\Js::from(...) }} or a {{ }} conditional there.');
    }

    public function test_the_guard_catches_a_directive_inside_component_attributes(): void
    {
        $compiled = Blade::compileString('<x-ui.button type="button" @click="go(@js($target))">Go</x-ui.button>');

        $this->assertMatchesRegularExpression('/(?<![\w@])@js\b/', $compiled, 'Blade started compiling directives in component attributes; this guard can be revisited.');
    }

    /** @return list<string> Built-in directive names (from BladeCompiler::compileXxx) plus custom ones. */
    private function directiveNames(): array
    {
        $names = array_keys(Blade::getCustomDirectives());
        foreach ((new ReflectionClass(BladeCompiler::class))->getMethods() as $method) {
            if (preg_match('/^compile([A-Z][A-Za-z]*)$/', $method->getName(), $match)) {
                $names[] = lcfirst($match[1]);
            }
        }

        // Longest first, so `@endforeach` is not reported as `@end`.
        $names = array_values(array_unique($names));
        usort($names, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        return $names;
    }
}
