<?php
namespace Mortise\Cli;

use Mortise\Build\Builder;
use Mortise\Build\Files;
use Mortise\Diagnostic;
use Mortise\Http\App;
use Mortise\Http\Kernel;
use Mortise\Http\Request;
use Mortise\Runtime\Context;

/**
 * The pages of a site as a test visits them: the real request handling, with no server.
 * What a browser itself would refuse (required, type="email") is not checked, so that submit() is.
 */
final class Visitor
{
    private const URL = 'http://127.0.0.1:8000';

    /** The path and query of the page shown; a full address once a redirect has left the site. */
    public string $path = '';
    public string $html = '';
    /** @var array<string, string> what was typed or picked, by field name */
    private array $typed = [];
    /** @var array<string, bool> the boxes that were clicked, by "name\0value" */
    private array $ticked = [];
    private ?Kernel $kernel = null;
    private ?\Throwable $error = null;
    private readonly string $work;

    public function __construct(private readonly string $root)
    {
        $this->work = "$root/.mortise/test-" . bin2hex(random_bytes(6));
    }

    /** @return list<Diagnostic> why the site cannot be visited; empty when it can */
    public function compile(): array
    {
        if ($this->kernel) {
            return [];
        }
        // A try that failed left its folder.
        Files::delete($this->work);
        $builder = new Builder($this->root);
        if ($problems = $builder->compileTo($this->work, 'M' . bin2hex(random_bytes(6)) . '_')) {
            return $problems;
        }
        $log = function (\Throwable $e): void {
            $this->error = $e;
        };
        $this->kernel = (new App("{$this->work}/private"))->kernel(debug: true, url: self::URL, paths: $builder->knownPaths(...), log: $log);

        return [];
    }

    /** A new visitor: no page, and storage/ that holds nothing. */
    public function reset(): void
    {
        [$this->path, $this->html, $this->typed, $this->ticked] = ['', '', [], []];
        Files::delete("{$this->work}/storage");
        Context::$storage = "{$this->work}/storage";
    }

    public function close(): void
    {
        Context::$storage = null;
        Files::delete($this->work);
    }

    /** Goes to an address and follows where it is sent. */
    public function open(string $address, ?array $post = null): void
    {
        for ($hops = 0; $hops < 5; $hops++) {
            if (preg_match('~^([a-z][a-z0-9+.-]*:|//)~i', $address)) {
                // Another site: where the visitor went is all there is to know.
                [$this->path, $this->html] = [$address, ''];

                return;
            }
            [$path, $query] = [...explode('?', explode('#', $address)[0], 2), ''];
            parse_str($query, $query);
            $this->error = null;
            $headers = ['origin' => self::URL, 'sec-fetch-site' => 'same-origin'];
            $response = $this->kernel->handle(new Request($post === null ? 'GET' : 'POST', $path, $query, $post ?? [], $headers, '127.0.0.1'));
            if ($this->error) {
                throw new \RuntimeException("\"$address\" failed: {$this->error->getMessage()}");
            }
            $location = $response->headers['Location'] ?? null;
            if ($location === null) {
                // A file of public/, which the web server hands out itself.
                if ($response->status === 404 && !str_contains($path, '..') && is_file("{$this->root}/public" . rawurldecode($path))) {
                    [$this->path, $this->html] = [$address, ''];

                    return;
                }
                if (!in_array($response->status, [200, 422, 429], true)) {
                    throw new \RuntimeException("\"$address\" answers {$response->status}");
                }
                [$this->path, $this->html, $this->typed, $this->ticked] = [$address, $response->body, [], []];

                return;
            }
            $address = self::resolve($location, $address);
            // 307 and 308 ask for the same post again.
            $post = in_array($response->status, [307, 308], true) ? $post : null;
        }
        throw new \RuntimeException("\"$address\" redirects without end");
    }

    /** The address that a link of the page at $from leads to. */
    private static function resolve(string $address, string $from): string
    {
        if (str_starts_with($address, self::URL . '/')) {
            return substr($address, strlen(self::URL));
        }
        if (preg_match('~^([a-z][a-z0-9+.-]*:|//)~i', $address)) {
            return $address;
        }
        // The part after "#" is never sent to the server.
        $address = explode('#', $address)[0];
        $path = explode('?', $from)[0];
        if ($address === '') {
            return $from;
        }
        if ($address[0] === '?') {
            return $path . $address;
        }
        [$to, $query] = [...explode('?', $address, 2), null];
        $to = $to[0] === '/' ? $to : substr($path, 0, strrpos($path, '/') + 1) . $to;
        $parts = [];
        foreach (explode('/', $to) as $part) {
            if ($part === '..') {
                count($parts) > 1 && array_pop($parts);
            } elseif ($part !== '.') {
                $parts[] = $part;
            }
        }
        if (preg_match('~/\.\.?$~', $to)) {
            $parts[] = '';
        }

        return implode('/', $parts) . ($query === null ? '' : "?$query");
    }

    /** @param array $field an element of the page */
    public function type(array $field, string $value): void
    {
        $this->typed[$field['attributes']['name'] ?? throw new \RuntimeException('That field has no name, so it is not sent')] = $value;
    }

    /** @param array $element a link, button, checkbox or radio of the page */
    public function click(array $element, string $words): void
    {
        $attributes = $element['attributes'];
        $type = strtolower($attributes['type'] ?? '');
        if ($type === 'checkbox' || $type === 'radio') {
            $this->tick($element);

            return;
        }
        if ($element['tag'] === 'a') {
            $href = $attributes['href'] ?? '';
            // A place on the same page loads nothing.
            if (!str_starts_with($href, '#')) {
                $this->open(self::resolve($href, $this->path));
            }

            return;
        }
        $form = array_values(array_filter($element['above'], fn ($one) => $one['tag'] === 'form'));
        if ($form === [] || in_array($type, ['button', 'reset'], true)) {
            throw new \RuntimeException("Nothing happens on \"$words\" without a script: it is not in a form that it sends");
        }
        $form = end($form);
        $fields = $this->fields($form);
        if (isset($attributes['name'])) {
            $fields[] = [$attributes['name'], $attributes['value'] ?? ''];
        }
        // Through a query string, so that "a[]" and "a[b]" arrive as PHP reads them.
        $sent = implode('&', array_map(fn ($field) => rawurlencode($field[0]) . '=' . rawurlencode($field[1]), $fields));
        $action = self::resolve($attributes['formaction'] ?? $form['attributes']['action'] ?? '', $this->path);
        if (strtolower($attributes['formmethod'] ?? $form['attributes']['method'] ?? '') === 'post') {
            parse_str($sent, $post);
            $this->open($action, $post);
        } else {
            $this->open(explode('?', $action, 2)[0] . "?$sent");
        }
    }

    private function tick(array $box): void
    {
        $name = $box['attributes']['name'] ?? '';
        $key = "$name\0" . ($box['attributes']['value'] ?? 'on');
        if (strtolower($box['attributes']['type']) === 'radio') {
            foreach (array_keys($this->ticked) as $other) {
                if (str_starts_with($other, "$name\0")) {
                    $this->ticked[$other] = false;
                }
            }
            // The others of its group are off, the one ticked in the HTML too.
            $this->ticked["$name\0"] = true;
            $this->ticked[$key] = true;

            return;
        }
        $this->ticked[$key] = !($this->ticked[$key] ?? isset($box['attributes']['checked']));
    }

    /** @return list<array{string, string}> what the form would send */
    private function fields(array $element): array
    {
        $sent = [];
        foreach ($element['children'] as $child) {
            if (is_string($child) || isset($child['attributes']['disabled'])) {
                continue;
            }
            $attributes = $child['attributes'];
            $name = $attributes['name'] ?? '';
            $type = strtolower($attributes['type'] ?? '');
            if ($name !== '' && $child['tag'] === 'textarea') {
                $sent[] = [$name, $this->typed[$name] ?? implode('', array_filter($child['children'], is_string(...)))];
            } elseif ($name !== '' && $child['tag'] === 'select') {
                $options = self::options($child);
                $chosen = array_values(array_filter($options, fn ($o) => isset($o['attributes']['selected'])))[0] ?? $options[0] ?? null;
                $value = $this->typed[$name] ?? ($chosen ? self::value($chosen) : null);
                if ($value !== null) {
                    $sent[] = [$name, $value];
                }
            } elseif ($name !== '' && $child['tag'] === 'input' && ($type === 'checkbox' || $type === 'radio')) {
                $value = $attributes['value'] ?? 'on';
                $picked = $type === 'radio' && isset($this->ticked["$name\0"]);
                if ($this->ticked["$name\0$value"] ?? (!$picked && isset($attributes['checked']))) {
                    $sent[] = [$name, $value];
                }
            } elseif ($name !== '' && $child['tag'] === 'input' && !in_array($type, ['submit', 'button', 'reset', 'file', 'image'], true)) {
                $sent[] = [$name, $this->typed[$name] ?? $attributes['value'] ?? ''];
            }
            if ($child['tag'] !== 'select' && $child['tag'] !== 'textarea') {
                array_push($sent, ...$this->fields($child));
            }
        }

        return $sent;
    }

    private static function options(array $element): array
    {
        $found = [];
        foreach ($element['children'] as $child) {
            if (!is_string($child)) {
                array_push($found, ...($child['tag'] === 'option' ? [$child] : self::options($child)));
            }
        }

        return $found;
    }

    private static function value(array $option): string
    {
        return $option['attributes']['value'] ?? trim(implode('', array_filter($option['children'], is_string(...))));
    }
}
