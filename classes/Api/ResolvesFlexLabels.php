<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Api;

use Grav\Common\Language\Language;
use Grav\Framework\Flex\FlexDirectory;
use Grav\Framework\Flex\FlexLabels;
use Grav\Plugin\FlexObjects\DirectoryLabels;
use function is_array;
use function is_string;

/**
 * Collection labels in the admin language: a plain-text label is looked up under its derived key
 * (`FLEX_<TYPE>.…`, see {@see DirectoryLabels}) in the API's admin language chain first, so a translation saved
 * in the Translations section replaces it. A label that is a language key already, and a label nobody translated,
 * go through `translateLabel()` exactly as before.
 *
 * The host uses the api plugin's `TranslatesAdminLabels` and primes its language chain per request.
 */
trait ResolvesFlexLabels
{
    /**
     * The admin language chain primed for this request, or null for the active site language.
     *
     * @return string[]|null
     */
    abstract protected function flexLabelLanguages(): ?array;

    /**
     * @param string|null $key The derived key, null on a Grav without derived keys.
     */
    protected function flexLabel(?string $key, string $text): string
    {
        $language = $key !== null && $text !== '' && !DirectoryLabels::isKey($text) ? ($this->grav['language'] ?? null) : null;
        if ($language instanceof Language) {
            $resolved = FlexLabels::resolve((string) $key, $text, $this->flexLabelLanguages(), $language);
            if ($resolved !== $text) {
                return $resolved;
            }
        }

        return $this->translateLabel($text);
    }

    /**
     * A directory's title: `$text` (a menu title, say) when given, else the blueprint title, looked up under
     * `FLEX_<TYPE>.TITLE`.
     */
    protected function flexDirectoryTitle(FlexDirectory $directory, mixed $text = null): string
    {
        if (is_string($text) && $text !== '') {
            return $this->flexLabel(DirectoryLabels::titleKey($directory->getFlexType()), $text);
        }

        return $this->translateLabel($this->flexTitleText($directory));
    }

    /**
     * The blueprint title under `FLEX_<TYPE>.TITLE` in the admin language, not passed through `translateLabel()`:
     * a title written as a language key comes back as it is, for a caller that translates config labels later.
     */
    protected function flexTitleText(FlexDirectory $directory): string
    {
        $title = method_exists($directory, 'getTranslatedTitle') ? (string) $directory->getTranslatedTitle($this->flexLabelLanguages()) : '';

        return $title !== '' ? $title : (string) $directory->getTitle();
    }

    protected function flexDirectoryDescription(FlexDirectory $directory): string
    {
        $description = method_exists($directory, 'getTranslatedDescription') ? (string) $directory->getTranslatedDescription($this->flexLabelLanguages()) : '';

        return $this->translateLabel($description !== '' ? $description : (string) ($directory->getDescription() ?? ''));
    }

    /**
     * A field's label, help or placeholder.
     *
     * @param string $part `LABEL`, `HELP`, `PLACEHOLDER` or `COLUMN`
     */
    protected function flexFieldLabel(string $type, string $field, string $part, string $text): string
    {
        return $this->flexLabel(DirectoryLabels::fieldKey($type, $field, $part), $text);
    }

    /**
     * Option labels of a field, value => label, each under its option key (options without one keep their text).
     *
     * @param array<string, string> $options
     * @return array<string, string>
     */
    protected function flexOptionLabels(string $type, string $field, array $options): array
    {
        $keys = DirectoryLabels::optionKeys($type, $field, array_keys($options));
        foreach ($options as $value => $label) {
            $options[$value] = $this->flexLabel($keys[(string) $value] ?? null, (string) $label);
        }

        return $options;
    }

    /**
     * The list config's column labels (`fields.<name>.field.label`, and the same in the related list of `detail`),
     * each under its `COLUMN` key.
     *
     * @param array<string, mixed> $list
     * @return array<string, mixed>
     */
    protected function flexListColumnLabels(string $type, array $list): array
    {
        if (isset($list['fields'])) {
            $list['fields'] = $this->flexColumns($type, $list['fields']);
        }

        $relatedType = $list['detail']['relation']['type'] ?? null;
        if (is_array($list['detail'] ?? null) && is_string($relatedType) && $relatedType !== '' && isset($list['detail']['fields'])) {
            $list['detail']['fields'] = $this->flexColumns($relatedType, $list['detail']['fields']);
        }

        return $list;
    }

    /**
     * @param mixed $columns
     * @return mixed
     */
    private function flexColumns(string $type, $columns)
    {
        if (!is_array($columns)) {
            return $columns;
        }

        foreach ($columns as $name => $column) {
            $label = is_array($column) ? ($column['field']['label'] ?? null) : null;
            if (is_string($label) && $label !== '') {
                $columns[$name]['field']['label'] = $this->flexFieldLabel($type, (string) $name, 'COLUMN', $label);
            }
        }

        return $columns;
    }
}
