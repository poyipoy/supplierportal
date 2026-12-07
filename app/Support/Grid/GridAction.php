<?php

namespace App\Support\Grid;

use InvalidArgumentException;
use JsonSerializable;

/**
 * Immutable typed row action descriptor emitted in GridResponse `data[].actions[]`.
 *
 * Actions are constructed server-side after policy/role authorization checks and
 * enforce strict URL scheme, HTTP method, tone, and icon validation.
 */
final readonly class GridAction implements JsonSerializable
{
    /** @var list<string> */
    public const ALLOWED_METHODS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'];

    /** @var list<string> */
    public const ALLOWED_TONES = ['default', 'primary', 'secondary', 'success', 'warning', 'danger', 'neutral'];

    /** @var list<string> */
    public const ALLOWED_TARGETS = ['_self', '_blank'];

    public string $url;

    public string $method;

    public function __construct(
        public string $key,
        public string $label,
        string $url,
        string $method = 'GET',
        public bool $primary = false,
        public string $tone = 'default',
        public bool $confirm = false,
        public ?string $confirmMessage = null,
        public ?string $icon = null,
        public bool $disabled = false,
        public ?string $target = null,
        public ?string $confirmTitle = null,
        public ?string $tooltip = null,
    ) {
        if (preg_match('/\A[A-Za-z0-9_.-]{1,64}\z/', $key) !== 1) {
            throw new InvalidArgumentException("Invalid grid action key [{$key}].");
        }

        if (trim($label) === '') {
            throw new InvalidArgumentException("Grid action [{$key}] must have a non-empty label.");
        }

        $this->url = GridUrl::assertSafe($url, "actions.{$key}.url");

        $normalizedMethod = strtoupper(trim($method));
        if (! in_array($normalizedMethod, self::ALLOWED_METHODS, true)) {
            throw new InvalidArgumentException("Unsupported HTTP method [{$method}] for grid action [{$key}].");
        }
        $this->method = $normalizedMethod;

        if (! in_array($tone, self::ALLOWED_TONES, true)) {
            throw new InvalidArgumentException("Unsupported tone [{$tone}] for grid action [{$key}].");
        }

        if ($icon !== null && preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', $icon) !== 1) {
            throw new InvalidArgumentException("Invalid icon name [{$icon}] for grid action [{$key}].");
        }

        if ($target !== null && ! in_array($target, self::ALLOWED_TARGETS, true)) {
            throw new InvalidArgumentException("Unsupported target [{$target}] for grid action [{$key}].");
        }
    }

    public static function make(
        string $key,
        string $label,
        string $url,
        string $method = 'GET',
        bool $primary = false,
        string $tone = 'default',
        bool $confirm = false,
        ?string $confirmMessage = null,
        ?string $icon = null,
        bool $disabled = false,
        ?string $target = null,
        ?string $confirmTitle = null,
        ?string $tooltip = null,
    ): self {
        return new self(
            key: $key,
            label: $label,
            url: $url,
            method: $method,
            primary: $primary,
            tone: $tone,
            confirm: $confirm,
            confirmMessage: $confirmMessage,
            icon: $icon,
            disabled: $disabled,
            target: $target,
            confirmTitle: $confirmTitle,
            tooltip: $tooltip,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $payload = [
            'key' => $this->key,
            'label' => $this->label,
            'url' => $this->url,
            'method' => $this->method,
            'primary' => $this->primary,
            'tone' => $this->tone,
            'confirm' => $this->confirm,
            'disabled' => $this->disabled,
        ];

        if ($this->confirmTitle !== null) {
            $payload['confirm_title'] = $this->confirmTitle;
        }

        if ($this->confirmMessage !== null) {
            $payload['confirm_message'] = $this->confirmMessage;
        }

        if ($this->icon !== null) {
            $payload['icon'] = $this->icon;
        }

        if ($this->target !== null) {
            $payload['target'] = $this->target;
        }

        if ($this->tooltip !== null && trim($this->tooltip) !== '') {
            $payload['tooltip'] = $this->tooltip;
        }

        return $payload;
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
