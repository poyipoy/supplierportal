<?php

namespace Tests\Feature\Security;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

class CspStaticMarkupComplianceTest extends TestCase
{
    private const INLINE_EVENT_PATTERN = '/\bon(?:click|dblclick|submit|change|input|beforeinput|compositionstart|compositionend|keydown|keyup|keypress|focus|blur|load|error|abort|mouseover|mouseout|mouseenter|mouseleave|mousedown|mouseup|pointerdown|pointerup|pointermove|pointerenter|pointerleave|pointercancel|pointerover|pointerout|auxclick|touchstart|touchend|touchmove|touchcancel|dragenter|dragover|dragleave|drop|reset|toggle|beforetoggle|close|copy|cut|paste|scroll|wheel|contextmenu|animationstart|animationiteration|animationend|transitionstart|transitionend|canplay|ended|play|pause|seeked|invalid|search|select|popstate|hashchange|resize|beforeunload|unload|pageshow|pagehide)\s*=/i';

    private const BLADE_DIRECTIVE_PATTERN = '/^@(?:if|elseif|else|endif|unless|endunless|isset|endisset|empty|endempty|auth|endauth|guest|endguest|env|endenv|production|endproduction|hasSection|sectionMissing|switch|case|default|endswitch|for|endfor|foreach|endforeach|forelse|endforelse|while|endwhile|continue|break|php|endphp|include|includeIf|includeWhen|includeUnless|includeFirst|each|once|endonce|push|endpush|pushOnce|endpushOnce|prepend|endprepend|stack|yield|section|endsection|show|extends|component|endcomponent|slot|endslot|props|aware|class|style|checked|selected|disabled|readonly|required|error|enderror|csrf|method|json|js|vite|can|cannot|canany|endcan|endcannot|endcanany|livewire|verbatim|endverbatim|dd|dump|lang|endlang|choice|trans|teleport|parent|overwrite|append|stop|inject|use|session|endsession|context|endcontext|bool|fragment|endfragment|persist|endpersist|modelable)\b/i';

    private const ALPINE_ATTR_PATTERN = '/(?:^|\s)((?:x-(?:data|show|if|for|text|html|model(?:\.[a-z0-9_-]+)*|init|effect|id|bind:[a-z0-9_.:-]+|on:[a-z0-9_.:-]+)|:[a-z][a-z0-9_.:-]*|@[a-z][a-z0-9_.:-]*))\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/is';

    public function test_blade_views_have_zero_inline_html_event_handlers_or_javascript_urls(): void
    {
        $violations = [];

        foreach ($this->bladeFiles() as [$relative, $source]) {
            $markupOnly = $this->stripScriptAndCommentBlocks($source);
            $lines = preg_split('/\r?\n/', $markupOnly) ?: [];

            foreach ($lines as $index => $line) {
                if (preg_match(self::INLINE_EVENT_PATTERN, $line, $match)) {
                    $violations[] = "{$relative}:".($index + 1)." inline handler `{$match[0]}`";
                }

                if (preg_match('/\b(?:href|src|action|formaction)\s*=\s*["\']?\s*javascript:/i', $line, $match)) {
                    $violations[] = "{$relative}:".($index + 1)." javascript URL `{$match[0]}`";
                }
            }
        }

        $this->assertSame([], $violations, "CSP markup violations detected:\n".implode("\n", $violations));
    }

    public function test_blade_views_contain_only_alpine_csp_compatible_expressions(): void
    {
        $violations = [];

        foreach ($this->bladeFiles() as [$relative, $source]) {
            $markupOnly = $this->stripScriptAndCommentBlocks($source);

            if (! preg_match_all(self::ALPINE_ATTR_PATTERN, $markupOnly, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
                continue;
            }

            foreach ($matches as $match) {
                $attr = $match[1][0];
                $rawValue = trim(($match[2][0] ?? '') !== '' ? $match[2][0] : ($match[3][0] ?? ''));
                $offset = $match[1][1];
                $line = substr_count(substr($markupOnly, 0, $offset), "\n") + 1;

                if (preg_match(self::BLADE_DIRECTIVE_PATTERN, $attr)) {
                    continue;
                }

                if ($this->isBladeComponentPhpProp($markupOnly, $offset, $attr, $rawValue)) {
                    continue;
                }

                // Neutralize PHP Blade interpolations (`{{ ... }}` and `@js(...)` scalar args)
                // so PHP array arrows (`['k' => $v]`) are not misread as JS arrow functions.
                $expr = $this->neutralizeBladeExpressions($rawValue);
                $lowerAttr = strtolower($attr);

                if ($lowerAttr === 'x-data') {
                    if (str_contains($expr, '{')) {
                        $violations[] = "{$relative}:{$line} {$attr} inline object literal";
                    }
                    if (str_contains($expr, '(') && ! preg_match('/^[A-Za-z_$][A-Za-z0-9_$]*\(\)$/', $expr)) {
                        $violations[] = "{$relative}:{$line} {$attr} factory arguments are not allowed";
                    }
                }

                $checks = [
                    'arrow function' => '/=>/',
                    'template literal' => '/`/',
                    'optional chaining' => '/\?\./',
                    'nullish coalescing' => '/\?\?/',
                    'spread operator' => '/\.\.\./',
                    'multi-statement' => '/;/',
                    'constructor call' => '/\bnew\s+[A-Z]/',
                    'global object access' => '/\b(?:window|document|localStorage|sessionStorage|console|navigator|history|location|Math|Object|Array|JSON|Number|String|Boolean|Date|Promise)\./',
                ];

                foreach ($checks as $label => $pattern) {
                    if (preg_match($pattern, $expr)) {
                        $violations[] = "{$relative}:{$line} {$attr} contains forbidden {$label}: `{$rawValue}`";
                    }
                }
            }
        }

        $this->assertSame([], $violations, "Alpine CSP expression violations detected:\n".implode("\n", $violations));
    }

    public function test_every_blade_x_data_component_is_registered_with_alpine_data(): void
    {
        $registered = [];
        $authRegistered = [];
        $jsIterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(resource_path('js')));

        foreach ($jsIterator as $file) {
            if (! $file->isFile() || ! str_ends_with($file->getFilename(), '.js')) {
                continue;
            }
            $js = file_get_contents($file->getPathname());
            if ($js === false) {
                continue;
            }
            if (preg_match_all('/Alpine\.data\(\s*[\'"]([^\'"]+)[\'"]/', $js, $matches)) {
                foreach ($matches[1] as $name) {
                    $registered[$name] = true;
                }
            }
        }

        // Auth/guest layouts load only resources/js/auth.js and the modules it imports.
        $authSources = [
            'auth.js',
            'toast-center.js',
            'alpine/ui-primitives.js',
            'alpine/auth-profile.js',
            'alpine/supplier-registration-wizard.js',
        ];
        foreach ($authSources as $relativeJs) {
            $path = resource_path('js/'.$relativeJs);
            if (! is_file($path)) {
                continue;
            }
            $js = file_get_contents($path);
            if ($js !== false && preg_match_all('/Alpine\.data\(\s*[\'"]([^\'"]+)[\'"]/', $js, $matches)) {
                foreach ($matches[1] as $name) {
                    $authRegistered[$name] = true;
                }
            }
        }

        $unregistered = [];
        foreach ($this->bladeFiles() as [$relative, $source]) {
            $markupOnly = $this->stripScriptAndCommentBlocks($source);
            if (! preg_match_all('/\bx-data\s*=\s*(?:"([^"]+)"|\'([^\']+)\')/', $markupOnly, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
                continue;
            }
            $isAuthLayoutView = preg_match('/@extends\(\s*[\'"]layouts\.(?:auth|guest)[\'"]\s*\)/', $source) === 1;
            foreach ($matches as $match) {
                $rawName = trim(($match[1][0] ?? '') !== '' ? $match[1][0] : ($match[2][0] ?? ''));
                $name = preg_replace('/\(\)$/', '', $rawName) ?? '';
                if ($name === '') {
                    continue;
                }
                $line = substr_count(substr($markupOnly, 0, $match[0][1]), "\n") + 1;
                if (! isset($registered[$name])) {
                    $unregistered[] = "{$relative}:{$line} x-data=\"{$rawName}\" is not registered with Alpine.data()";
                } elseif ($isAuthLayoutView && ! isset($authRegistered[$name])) {
                    $unregistered[] = "{$relative}:{$line} x-data=\"{$rawName}\" uses auth/guest layout but is not registered in auth.js";
                }
            }
        }

        $this->assertSame([], $unregistered, "Unregistered Alpine x-data components detected:\n".implode("\n", $unregistered));
    }

    /**
     * @return list<array{0: string, 1: string}>
     */
    private function bladeFiles(): array
    {
        $viewRoot = resource_path('views');
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($viewRoot));
        $files = [];

        foreach ($iterator as $file) {
            if (! $file->isFile() || ! str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }

            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($viewRoot) + 1));
            $source = file_get_contents($file->getPathname());
            if ($source !== false) {
                $files[] = [$relative, $source];
            }
        }

        sort($files);

        return $files;
    }

    private function isBladeComponentPhpProp(string $markup, int $offset, string $attr, string $value): bool
    {
        if (! str_starts_with($attr, ':')) {
            return false;
        }

        if (preg_match('/^\$(?:event|refs|el|store|data|dispatch|nextTick|watch|id|root|persist)\b/', $value)) {
            return false;
        }

        $tagStart = strrpos(substr($markup, 0, $offset), '<');
        $isComponentTag = $tagStart !== false && str_starts_with(substr($markup, $tagStart, 3), '<x-');

        if (preg_match('/^(?:\$|__\(|\\\\|route\(|old\(|asset\(|auth\(|config\(|request\(|collect\(|count\(|app\(|url\(|sprintf\(|number_format\(|trans\(|date\(|\[)/', $value)) {
            return true;
        }

        if ($isComponentTag) {
            if (str_contains($value, '->') || str_contains($value, '::') || in_array($value, ['true', 'false', 'null'], true) || ctype_digit($value)) {
                return true;
            }

            // Recognize PHP expressions (casts, coalescing, string concatenation) referencing PHP `$variables`
            // while never exempting Alpine magics (`$event`, `$refs`, `$el`, etc.).
            if (preg_match('/(?<![A-Za-z0-9_])\$(?!event\b|refs\b|el\b|store\b|data\b|dispatch\b|nextTick\b|watch\b|id\b|root\b|persist\b)[A-Za-z_][A-Za-z0-9_]*/', $value)) {
                return true;
            }
        }

        return false;
    }

    private function neutralizeBladeExpressions(string $value): string
    {
        // Replace @js(...) balanced parens with a harmless JS string literal placeholder.
        $output = '';
        $length = strlen($value);
        $i = 0;

        while ($i < $length) {
            if (substr($value, $i, 4) === '@js(') {
                $depth = 0;
                $j = $i + 3;
                while ($j < $length) {
                    $char = $value[$j];
                    if ($char === '(') {
                        $depth++;
                    } elseif ($char === ')') {
                        $depth--;
                        if ($depth === 0) {
                            $output .= "'_js_'";
                            $i = $j + 1;
                            break;
                        }
                    }
                    $j++;
                }
                if ($depth !== 0) {
                    $output .= substr($value, $i);
                    break;
                }

                continue;
            }

            $output .= $value[$i];
            $i++;
        }

        $output = preg_replace('/\{\{.*?\}\}/s', "'_blade_'", $output) ?? $output;

        return preg_replace('/\{!!.*?!!\}/s', "'_blade_'", $output) ?? $output;
    }

    /**
     * Blank out `<script>...</script>` bodies (preserving line numbers) so JS variables such as
     * `const onKeyDown = ...` inside inline script tags are not mistaken for HTML attributes.
     */
    private function stripScriptAndCommentBlocks(string $source): string
    {
        $blankLines = static fn (array $matches): string => preg_replace('/[^\n]/', ' ', $matches[0]) ?? '';

        $withoutBladeComments = preg_replace_callback('/\{\{--.*?--\}\}/s', $blankLines, $source) ?? $source;

        return preg_replace_callback(
            '/<script\b[^>]*>.*?<\/script>/is',
            $blankLines,
            $withoutBladeComments
        ) ?? $withoutBladeComments;
    }
}
