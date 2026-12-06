<?php

/*
|--------------------------------------------------------------------------
| Business types, their product templates, and the attribute names
|--------------------------------------------------------------------------
|
| `PRD-002` — «خصائص وقوالب حسب نوع النشاط» / *attributes and templates by
| business type*. The LIST lives in `config/business_types.php`; this file is
| only what each machine name is CALLED on screen.
|
| **A GROUP FILE AND NOT THE JSON CATALOGUE, AND THAT IS MEASURED RATHER THAN
| PREFERRED.** `BusinessTypeRegistry::labelFor()` asks for
| `business_type.<name>` and `fieldLabel()` for `business_type.field.<name>`.
| Laravel resolves a DOTTED key through `resources/lang/<locale>/<group>.php`,
| so the same string sitting in `en.json` is never read — the `kyc.php`
| precedent, where exactly that was found by measurement.
|
| **A MISSING ENTRY IS SILENT AND LOOKS CORRECT, which is why both locales are
| a ratchet.** `humanisedOrTranslated()` falls back to
| `ucwords(str_replace('_', ' ', $name))`, so a type added to the config with no
| Arabic string renders *readable English words* on the Arabic product form —
| no key leak, no error, no log line. `BusinessTypeTaxonomyTranslationTest`
| asserts every config name has an entry in BOTH files, in both directions, so
| a type cannot arrive without its strings and a string cannot outlive its type.
|
| TEMPLATES AND FIELDS SHARE THE `field` NAMESPACE because `fieldLabel()` is
| what the product form calls for both. No template name collides with a field
| name and the ratchet asserts that too.
|
| THE LIST'S PROVENANCE is in `config/business_types.php`'s header: it is the
| coordinator's working default of 2026-12-06, not an owner-supplied taxonomy.
*/

return [

    /* ---------------------------------------------------------------- business types */
    'groceries' => 'Groceries and foodstuffs',
    'clothing' => 'Clothing and textiles',
    'electronics' => 'Electronics and mobile',
    'home_and_furniture' => 'Home and furniture',
    'beauty' => 'Beauty and personal care',
    'pharmacy' => 'Pharmacy and health',
    'books_and_stationery' => 'Books and stationery',
    'toys' => 'Toys',
    'sports' => 'Sports and outdoors',
    'jewellery' => 'Jewellery and accessories',
    'auto_parts' => 'Auto parts',
    'hardware' => 'Hardware and building supplies',
    'agriculture' => 'Agricultural supplies',
    'crafts' => 'Crafts and gifts',
    'digital_goods' => 'Digital goods and services',
    'general' => 'General store',

    'field' => [

        /* ------------------------------------------------------------------- templates */
        'packaged_food' => 'Packaged food',
        'fresh_produce' => 'Fresh produce',
        'garment' => 'A garment',
        'home_textile' => 'Home textiles',
        'mobile_device' => 'A phone or tablet',
        'appliance' => 'An electrical appliance',
        'furniture' => 'A piece of furniture',
        'kitchenware' => 'Kitchen and tableware',
        'skincare' => 'Skin or hair care',
        'fragrance' => 'A fragrance',
        'medicine' => 'A medicine',
        'medical_supply' => 'A medical supply',
        'book' => 'A book',
        'stationery' => 'Stationery',
        'toy' => 'A toy',
        'game' => 'A board game or puzzle',
        'equipment' => 'Sports equipment',
        'outdoor_gear' => 'Camping and outdoor gear',
        'fine_jewellery' => 'Gold or silver',
        'accessory' => 'An accessory',
        'spare_part' => 'A spare part',
        'car_care' => 'Oils and car care',
        'building_material' => 'A building material',
        'tool' => 'A tool',
        'seed_or_seedling' => 'Seeds or seedlings',
        'input' => 'Fertiliser or treatment',
        'handmade' => 'A handmade piece',
        'gift_set' => 'A gift set',
        'digital_download' => 'A download or licence',
        'service' => 'A service',
        'anything' => 'Anything',

        /* ---------------------------------------------------------------------- fields */
        'brand' => 'Brand',
        'model' => 'Model',
        'size' => 'Size',
        'colour' => 'Colour',
        'material' => 'Material',
        'weight' => 'Weight',
        'dimensions' => 'Dimensions',
        'country_of_origin' => 'Country of origin',
        'expiry_date' => 'Expiry date',
        'storage_instructions' => 'How it must be stored',
        'ingredients' => 'Ingredients',
        'net_quantity' => 'Net quantity',
        'fabric' => 'Fabric',
        'fit' => 'Fit',
        'care_instructions' => 'Washing and care',
        'intended_wearer' => 'Intended wearer',
        'warranty_period' => 'Warranty period',
        'power_rating' => 'Power rating',
        'storage_capacity' => 'Storage capacity',
        'screen_size' => 'Screen size',
        'connectivity' => 'Connectivity',
        'assembly_required' => 'Needs assembling',
        'room' => 'Room it is for',
        'skin_type' => 'Skin type',
        'volume' => 'Volume',
        'active_ingredient' => 'Active ingredient',
        'prescription_required' => 'Needs a prescription',
        'dosage_form' => 'Dosage form',
        'author' => 'Author',
        'publisher' => 'Publisher',
        'language' => 'Language',
        'page_count' => 'Number of pages',
        'age_range' => 'Age range',
        'safety_certification' => 'Safety certification',
        'batteries_needed' => 'Batteries needed',
        'sport' => 'Sport',
        'metal' => 'Metal',
        'carat' => 'Carat',
        'stone' => 'Stone',
        'weight_in_grams' => 'Weight in grams',
        'vehicle_make' => 'Vehicle make',
        'vehicle_model' => 'Vehicle model',
        'model_years' => 'Model years it fits',
        'part_number' => 'Part number',
        'grade' => 'Grade',
        'coverage' => 'Area it covers',
        'crop' => 'Crop it is for',
        'made_by' => 'Made by',
        'occasion' => 'Occasion',
        'licence_type' => 'Licence type',
        'delivery_method' => 'How it reaches the buyer',
        'duration' => 'How long it lasts',
        'pack_size' => 'Units in a pack',
        'voltage' => 'Voltage',
        'finish' => 'Finish',
    ],

];
