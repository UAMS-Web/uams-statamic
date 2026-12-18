<?php

declare(strict_types=1);

/**
 * Custom fieldtype publish UI and validation attribute labels.
 *
 * The Person Name fieldtype's labels moved with it into `uams-web/aether-people`,
 * which reads them as `aether-people::fieldtypes.person_name.*` (#696).
 *
 * Quantitative Value (`App\Fieldtypes\QuantitativeValue`, `QuantitativeValueFieldtype.vue`):
 * `statamic::fieldtypes.quantitative_value.*`.
 *
 * The Schema Type, Partial Date and GPS fieldtypes read their labels from their own add-ons, as
 * `aether-schema::fieldtypes.schema_type.*` and `aether-fieldtypes::fieldtypes.partial_date.*` and
 * `.gps.*`, so the site keeps no copy of them (#2124).
 */
return [

    /*
    |--------------------------------------------------------------------------
    | Custom Fieldtype Attributes
    |--------------------------------------------------------------------------
    |
    | The following language lines are used to swap attribute placeholders with
    | something more reader friendly such as "Full First Name (Text)" instead of
    | "first_name.text". This simply helps us make messages a little cleaner.
    |
    */

    /*
     * Quantitative Value fieldtype (`App\Fieldtypes\QuantitativeValue`,
     * `QuantitativeValueFieldtype.vue`).
     */
    'quantitative_value.title' => 'Quantitative Value',

    'quantitative_value.config.section_mode' => 'Mode',
    'quantitative_value.config.mode_display' => 'Mode',
    'quantitative_value.config.mode_option_number' => 'Number',
    'quantitative_value.config.mode_option_duration' => 'Duration',
    'quantitative_value.config.number_mode_display' => 'Number mode',
    'quantitative_value.config.number_mode_option_integer' => 'Integer',
    'quantitative_value.config.number_mode_option_float' => 'Float',

    'quantitative_value.config.unit_code_enabled_display' => 'Unit Code',
    'quantitative_value.config.unit_code_enabled_instructions' => 'The unit of measurement given using the UN/CEFACT Common Code (three characters) or a URL. Other codes than the UN/CEFACT Common Code may be used with a prefix followed by a colon.',
    'quantitative_value.config.unit_code_required_display' => 'Unit Code required',
    'quantitative_value.config.unit_text_enabled_display' => 'Unit Text',
    'quantitative_value.config.unit_text_enabled_instructions' => 'A string or text indicating the unit of measurement. This is useful if you cannot provide a standard unit code.',
    'quantitative_value.config.unit_text_required_display' => 'Unit Text required',

    'quantitative_value.config.section_components' => 'Components',
    'quantitative_value.config.major_components_display' => 'Major components',
    'quantitative_value.config.major_components_instructions' => 'Select at least one: Value, Minimum, and/or Maximum.',
    'quantitative_value.config.major_option_value' => 'Value',
    'quantitative_value.config.major_option_min' => 'Minimum',
    'quantitative_value.config.major_option_max' => 'Maximum',
    'quantitative_value.config.value_required_display' => 'Value required',
    'quantitative_value.config.min_required_display' => 'Minimum required',
    'quantitative_value.config.max_required_display' => 'Maximum required',
    'quantitative_value.config.number_single_storage_display' => 'Single-component storage (number)',
    'quantitative_value.config.number_single_storage_instructions' => 'When only one major component is enabled: nested keeps YAML as a one-key object; flat stores a scalar at the field root.',
    'quantitative_value.config.number_single_storage_option_nested' => 'Nested object',
    'quantitative_value.config.number_single_storage_option_flat' => 'Scalar (flat)',

    'quantitative_value.config.section_duration_units' => 'Duration units',
    'quantitative_value.config.duration_units_display' => 'Time units',
    'quantitative_value.config.duration_units_instructions' => 'Select at least one unit.',
    'quantitative_value.config.duration_unit_years' => 'Years',
    'quantitative_value.config.duration_unit_months' => 'Months',
    'quantitative_value.config.duration_unit_weeks' => 'Weeks',
    'quantitative_value.config.duration_unit_days' => 'Days',
    'quantitative_value.config.duration_unit_hours' => 'Hours',
    'quantitative_value.config.duration_unit_minutes' => 'Minutes',
    'quantitative_value.config.duration_unit_seconds' => 'Seconds',
    'quantitative_value.config.unit_years_required_display' => 'Years required',
    'quantitative_value.config.unit_months_required_display' => 'Months required',
    'quantitative_value.config.unit_weeks_required_display' => 'Weeks required',
    'quantitative_value.config.unit_days_required_display' => 'Days required',
    'quantitative_value.config.unit_hours_required_display' => 'Hours required',
    'quantitative_value.config.unit_minutes_required_display' => 'Minutes required',
    'quantitative_value.config.unit_seconds_required_display' => 'Seconds required',
    'quantitative_value.config.duration_single_unit_presentation_display' => 'Single-unit presentation (duration)',
    'quantitative_value.config.duration_single_unit_presentation_instructions' => 'When only one time unit is enabled: grouped shows Value / Min / Max sections; inline uses compact labels. Stored YAML shape is unchanged.',
    'quantitative_value.config.duration_single_unit_option_grouped' => 'Grouped',
    'quantitative_value.config.duration_single_unit_option_inline' => 'Inline labels',

    'quantitative_value.field.value' => 'Value',
    'quantitative_value.field.minimum' => 'Minimum',
    'quantitative_value.field.maximum' => 'Maximum',
    'quantitative_value.field.unit_code' => 'Unit Code',
    'quantitative_value.field.unit_text' => 'Unit Text',
    'quantitative_value.field.duration_unit.years' => 'Years',
    'quantitative_value.field.duration_unit.months' => 'Months',
    'quantitative_value.field.duration_unit.weeks' => 'Weeks',
    'quantitative_value.field.duration_unit.days' => 'Days',
    'quantitative_value.field.duration_unit.hours' => 'Hours',
    'quantitative_value.field.duration_unit.minutes' => 'Minutes',
    'quantitative_value.field.duration_unit.seconds' => 'Seconds',
    'quantitative_value.field.duration_flat_label_value' => ':unit :label',
    'quantitative_value.field.duration_flat_label_min' => ':label :unit',
    'quantitative_value.field.duration_flat_label_max' => ':label :unit',

    'quantitative_value.validation.duration_subfield' => ':major — :unit',
];
