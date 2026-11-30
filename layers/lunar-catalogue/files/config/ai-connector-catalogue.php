<?php

declare(strict_types=1);

/*
 * The catalogue tools of the AI connector for laravel-lunar (addon `ai-connector`, layer `lunar-catalogue`).
 */
return [
    /*
     * The handle of the Lunar attribute (the product's `attribute_data`) behind each text field an assistant may propose, per language.
     * A field with no handle is not offered: it is not in the tools' input, and a proposal for it is refused. Lunar's installer creates `name`
     * and `description` and no SEO attributes, so the SEO fields are off until the project has attributes for them: create them in the
     * panel (type "Translated text"), map them to the product types and name them here. A project whose ERP owns the names or the
     * descriptions (indcom_eshop) empties the handle of that field. `name` is required (a draft has a name).
     *
     * An attribute is written only when the product's type maps it and it is a translated text: a text that does not depend on the
     * language, or any other field type, is refused rather than overwritten.
     */
    'fields' => [
        'name' => env('AI_CONNECTOR_CATALOGUE_NAME_ATTRIBUTE', 'name'),
        'description' => env('AI_CONNECTOR_CATALOGUE_DESCRIPTION_ATTRIBUTE', 'description'),
        'seo_title' => env('AI_CONNECTOR_CATALOGUE_SEO_TITLE_ATTRIBUTE'),
        'seo_description' => env('AI_CONNECTOR_CATALOGUE_SEO_DESCRIPTION_ATTRIBUTE'),
    ],
];
