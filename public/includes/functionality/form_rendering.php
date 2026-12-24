<?php

/**
 * Renders a libAllure form element for formElements.tpl ({$element|render_element nofilter}).
 *
 * Most elements escape their own values, but ElementSelect, ElementRadio, ElementMultiCheck and
 * ElementAutoSelect print option labels (venue and organizer titles, among others) as they are.
 * Their labels are escaped here, on a copy, before libAllure renders it. vendor/ is managed by
 * composer, so it is not patched.
 */

use libAllure\Element;
use libAllure\ElementAutoSelect;
use libAllure\ElementMultiCheck;
use libAllure\ElementRadio;
use libAllure\ElementSelect;

function lanlistEscapeHtml(mixed $value): mixed
{
    return is_string($value) ? htmlspecialchars($value, ENT_QUOTES, 'UTF-8') : $value;
}

/**
 * @param array<int|string, mixed> $options
 * @return array<int|string, mixed>
 */
function lanlistEscapeOptionLabels(array $options): array
{
    $escaped = [];
    foreach ($options as $key => $label) {
        $escaped[is_string($key) ? lanlistEscapeHtml($key) : $key] = lanlistEscapeHtml($label);
    }

    return $escaped;
}

function lanlistRenderFormElement(Element $element): string
{
    $property = match (true) {
        $element instanceof ElementSelect, $element instanceof ElementRadio, $element instanceof ElementAutoSelect => 'options',
        $element instanceof ElementMultiCheck => 'values',
        default => null,
    };

    if ($property === null) {
        return (string) $element->render();
    }

    $copy = clone $element;
    $ref = new ReflectionProperty($copy, $property);
    $ref->setValue($copy, lanlistEscapeOptionLabels((array) $ref->getValue($copy)));

    if ($copy instanceof ElementAutoSelect) {
        // It also prints its value raw.
        $copy->setValue(lanlistEscapeHtml($copy->getValue()));
    } elseif (is_string($copy->getValue() ?? null)) {
        // Keep selection working for string keys that escaping changed.
        $copy->setValue(lanlistEscapeHtml($copy->getValue()));
    }

    return (string) $copy->render();
}

/** JSON flags for anything printed inside a <script> element: <, >, & and quotes become \u escapes. */
const LANLIST_JSON_SCRIPT_FLAGS = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE;

/** Smarty {$value|json nofilter}: a JS literal that is safe inside a <script> element. */
function lanlistJsonForScript(mixed $value): string
{
    return (string) json_encode($value, LANLIST_JSON_SCRIPT_FLAGS | JSON_INVALID_UTF8_SUBSTITUTE);
}

