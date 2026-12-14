<?php

namespace App\Services\Push;

/**
 * Sorts notifications into the categories users switch push on and off
 * for (config/push.php): by the "type" in their data, else by class name.
 */
class NotificationCategories
{
    public function __construct(private readonly array $config) {}

    public function for(?string $type, ?string $class = null): string
    {
        if ($type !== null && isset($this->config['types'][$type])) {
            return $this->config['types'][$type];
        }

        $name = $class ? class_basename($class) : '';
        foreach ($this->config['class_patterns'] ?? [] as $pattern => $category) {
            if ($name !== '' && preg_match($pattern, $name)) {
                return $category;
            }
        }

        return 'general';
    }

    public function isPushable(string $category): bool
    {
        return in_array($category, $this->all(), true);
    }

    /** The categories a user can turn push on or off for. */
    public function all(): array
    {
        return array_values($this->config['push_categories'] ?? []);
    }
}
