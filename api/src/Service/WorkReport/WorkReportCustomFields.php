<?php

declare(strict_types=1);

namespace MyInvoice\Service\WorkReport;

/** Definice a výstupní pravidla tří stabilně pojmenovaných polí práce. */
final class WorkReportCustomFields
{
    public const KEYS = ['custom_text_1', 'custom_text_2', 'custom_text_3'];
    public const MAX_LENGTH = 255;
    public const LABEL_MAX_LENGTH = 60;

    public static function validate(mixed $value): ?array
    {
        if ($value === null) return null;
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            throw new \InvalidArgumentException('Vlastní pole výkazu musí být objekt nebo null.');
        }
        $result = [];
        foreach ($value as $key => $definition) {
            if (!in_array($key, self::KEYS, true) || !is_array($definition)
                || array_diff(array_keys($definition), ['enabled', 'label']) !== []) {
                throw new \InvalidArgumentException('Neplatná definice vlastního pole výkazu: ' . $key . '.');
            }
            $enabled = array_key_exists('enabled', $definition) ? $definition['enabled'] : false;
            $label = array_key_exists('label', $definition) ? $definition['label'] : '';
            if (!is_bool($enabled) || !is_string($label)) {
                throw new \InvalidArgumentException('Vlastní pole vyžaduje logickou volbu a textový název.');
            }
            $label = trim($label);
            if (mb_strlen($label) > self::LABEL_MAX_LENGTH || ($enabled && $label === '')) {
                throw new \InvalidArgumentException('Zapnuté vlastní pole musí mít název dlouhý 1–60 znaků.');
            }
            $result[$key] = ['enabled' => $enabled, 'label' => $label];
        }
        return $result === [] ? null : $result;
    }

    public static function decode(mixed $value): ?array
    {
        if (is_string($value)) $value = json_decode($value, true);
        return self::validate($value);
    }

    public static function encode(?array $value): ?string
    {
        return $value === null ? null : json_encode((object) $value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    public static function value(mixed $value): ?string
    {
        if ($value === null) return null;
        if (!is_string($value)) throw new \InvalidArgumentException('Hodnota musí být text nebo null.');
        $value = trim($value);
        if (mb_strlen($value) > self::MAX_LENGTH) throw new \InvalidArgumentException('Hodnota může mít nejvýše 255 znaků.');
        return $value === '' ? null : $value;
    }

    /** Filtruje pouze nová pole, takže nemění dosavadní proměnné e-mailových šablon. */
    public static function forRecipient(array $report): array
    {
        $definitions = self::decode($report['effective_custom_fields'] ?? null) ?? [];
        $options = $report['effective_display_options'] ?? WorkReportDisplayOptions::resolve(null, $report['display_options'] ?? null);
        $visible = array_filter($definitions, static fn (array $def, string $key): bool => $def['enabled'] && !empty($options[$key]), ARRAY_FILTER_USE_BOTH);
        foreach ($report['items'] ?? [] as $index => $item) {
            foreach (self::KEYS as $key) {
                if (!isset($visible[$key])) unset($report['items'][$index][$key]);
            }
        }
        unset($report['custom_fields'], $report['custom_fields_defaults'], $report['effective_custom_fields']);
        if ($visible !== []) $report['effective_custom_fields'] = $visible;
        return $report;
    }
}
