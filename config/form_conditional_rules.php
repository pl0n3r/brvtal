<?php
declare(strict_types=1);

require_once __DIR__ . '/form_schema.php';

function brvtalFormConditionalRulesFail(): never
{
    throw new InvalidArgumentException('FORM_CONDITIONS_INVALID');
}

/** Choice values only: never read consent, free text, dates or entire submission payloads. */
function brvtalFormConditionalChoiceMatchesType(array $field, mixed $value): bool
{
    return match ($field['type']) {
        'select', 'radio' => is_string($value) && strlen($value) <= 64
            && in_array($value, array_column($field['options'], 'value'), true),
        'checkbox' => is_bool($value),
        default => false,
    };
}

/**
 * Separate, prospective visibility contract v1. Not a published schema extension.
 * The caller must supply a trusted, privacy-reviewed list of non-sensitive choice
 * field IDs independently of the rules. Field type alone cannot establish sensitivity.
 * This helper performs no authorization, persistence, submission or rendering.
 *
 * @return array{fields: array, rules: array, sources: array}
 */
function brvtalFormConditionalRulesCompile(
    mixed $definition,
    mixed $contract,
    mixed $nonSensitiveSources
): array {
    $fields = brvtalFormSchemaValidate($definition);
    if (!is_array($contract) || count($contract) !== 2
        || ($contract['version'] ?? null) !== 1
        || !is_array($contract['rules'] ?? null) || !array_is_list($contract['rules'])
        || count($contract['rules']) > 31
        || !is_array($nonSensitiveSources) || !array_is_list($nonSensitiveSources)
        || count($nonSensitiveSources) > 32) {
        brvtalFormConditionalRulesFail();
    }
    $allowed = [];
    foreach ($nonSensitiveSources as $source) {
        if (!brvtalFormSchemaId($source) || !isset($fields[$source]) || isset($allowed[$source])
            || !in_array($fields[$source]['type'], ['select', 'radio', 'checkbox'], true)) {
            brvtalFormConditionalRulesFail();
        }
        $allowed[$source] = true;
    }

    $rules = [];
    $sources = [];
    foreach ($contract['rules'] as $rule) {
        if (!is_array($rule) || count($rule) !== 3
            || !brvtalFormSchemaId($rule['target'] ?? null)
            || !brvtalFormSchemaId($rule['source'] ?? null)
            || !array_key_exists('equals', $rule)) {
            brvtalFormConditionalRulesFail();
        }
        $target = $rule['target'];
        $source = $rule['source'];
        if (!isset($fields[$target], $allowed[$source]) || isset($rules[$target])
            || $fields[$target]['type'] === 'consent'
            || $fields[$source]['order'] >= $fields[$target]['order']
            || !brvtalFormConditionalChoiceMatchesType($fields[$source], $rule['equals'])) {
            brvtalFormConditionalRulesFail();
        }
        // Strictly earlier source plus unique target prevents self-reference and cycles.
        $rules[$target] = $rule;
        $sources[$source] = $fields[$source];
    }
    return ['fields' => $fields, 'rules' => $rules, 'sources' => $sources];
}

/** Return the validated rules keyed by target; never modify the original definition. */
function brvtalFormConditionalRulesValidate(mixed $definition, mixed $contract, mixed $nonSensitiveSources): array
{
    return brvtalFormConditionalRulesCompile($definition, $contract, $nonSensitiveSources)['rules'];
}

/**
 * Evaluate visibility only, in declared field order. Supply only rule source values,
 * not a submission payload. A missing or hidden source cannot reveal a dependent
 * field, even when a stale value was supplied. Required/consent validation is unchanged.
 */
function brvtalFormConditionalVisibility(
    mixed $definition,
    mixed $contract,
    mixed $nonSensitiveSources,
    mixed $choiceValues
): array {
    $compiled = brvtalFormConditionalRulesCompile($definition, $contract, $nonSensitiveSources);
    $sources = $compiled['sources'];
    if (!is_array($choiceValues) || count($choiceValues) > count($sources)) {
        brvtalFormConditionalRulesFail();
    }
    foreach ($choiceValues as $id => $value) {
        if (!isset($sources[$id]) || !brvtalFormConditionalChoiceMatchesType($sources[$id], $value)) {
            brvtalFormConditionalRulesFail();
        }
    }

    $visibility = [];
    foreach (array_keys($compiled['fields']) as $id) {
        $rule = $compiled['rules'][$id] ?? null;
        $visibility[$id] = $rule === null || (
            $visibility[$rule['source']] === true
            && array_key_exists($rule['source'], $choiceValues)
            && $choiceValues[$rule['source']] === $rule['equals']
        );
    }
    return $visibility;
}
