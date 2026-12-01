<?php

namespace Chargit\AddressComponent;

use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;

class AddressGroup
{
    /**
     * Create an address form fieldset with postcode lookup functionality.
     *
     * @param  string  $prefix  The form field prefix for nested data (e.g., 'address' for 'address.street')
     * @param  bool  $required  Whether the address fields are required
     */
    public const COUNTRIES = [
        'NLD' => 'Nederland',
        'BEL' => 'België',
        'DEU' => 'Duitsland',
        'FRA' => 'Frankrijk',
        'LUX' => 'Luxemburg',
    ];

    /**
     * ISO 3166-1 alpha-2 to alpha-3, limited to the countries above.
     */
    private const ALPHA2_TO_ALPHA3 = [
        'NL' => 'NLD',
        'BE' => 'BEL',
        'DE' => 'DEU',
        'FR' => 'FRA',
        'LU' => 'LUX',
    ];

    /**
     * Normalise a country into one of the alpha-3 codes the country Select can
     * actually render, falling back to the Netherlands.
     *
     * Callers hydrate this form from all kinds of backends, and not every one
     * of them returns alpha-3. A value that has no matching option renders as
     * an empty field and then trips the required rule on save, and any country
     * other than NLD sends the lookup down the foreign geocoding path where a
     * Dutch address is never found.
     *
     * The empty string is the case worth naming: it is what an API returns for
     * "no country", `?? 'NLD'` does not catch it, and it survives `isset()`.
     */
    public static function normalizeCountry(mixed $value): string
    {
        $code = strtoupper(trim((string) $value));

        $code = self::ALPHA2_TO_ALPHA3[$code] ?? $code;

        return isset(self::COUNTRIES[$code]) ? $code : 'NLD';
    }

    /**
     * Create an address form fieldset with postcode lookup functionality.
     *
     * @param  string  $prefix  The form field prefix for nested data (e.g., 'address' for 'address.street')
     * @param  bool|Closure  $required  Whether the address fields are required. Accepts a Closure so callers can make the address optional based on form state (e.g. a not-yet-activated user).
     * @param  bool  $showCoordinates  Whether to show latitude/longitude as visible fields
     * @param  bool  $coordinatesRequired  Whether GPS coordinates are required (only effective with $showCoordinates)
     */
    public static function make(string $prefix = 'address', bool|Closure $required = true, bool $showCoordinates = false, bool $coordinatesRequired = false): Grid
    {
        return Grid::make()
            ->schema([
                TextInput::make($prefix.'.postalCode')
                    ->label('Postcode')
                    ->required($required)
                    ->maxLength(10)
                    ->autocomplete('postal-code')
                    // Een Nederlandse postcode moet altijd 4 cijfers + 2 letters
                    // bevatten (bijv. 1234 AB). Zonder de letters levert de
                    // postcode-lookup een verkeerde straat op, dus we blokkeren
                    // het opslaan van een onvolledige postcode.
                    ->rules([
                        fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($prefix, $get): void {
                            $country = self::normalizeCountry($get($prefix.'.country'));

                            if ($country === 'NLD' && filled($value) && ! self::isCompleteDutchPostalCode((string) $value)) {
                                $fail('Vul een geldige postcode in, bijvoorbeeld 1234 AB.');
                            }
                        },
                    ])
                    // Een geplakte postcode bevat vaak een harde spatie of een
                    // onzichtbaar teken; zie PostcodeLookupService::normalizePostalCode().
                    // Valideer en bewaar de opgeschoonde waarde, en toon die ook
                    // in het veld, zodat de klant ziet wat er opgeslagen wordt.
                    ->afterStateHydrated(fn (TextInput $component, Get $get, ?string $state) => $component->state(self::normalizePostalCodeFor($prefix, $get, $state)))
                    ->mutateStateForValidationUsing(fn (Get $get, ?string $state): ?string => self::normalizePostalCodeFor($prefix, $get, $state))
                    ->dehydrateStateUsing(fn (Get $get, ?string $state): ?string => self::normalizePostalCodeFor($prefix, $get, $state))
                    ->live(onBlur: true)
                    ->afterStateUpdated(function (Get $get, Set $set, ?string $state) use ($prefix) {
                        if (blank($state)) {
                            self::clearLookupResults($prefix, $set);

                            return;
                        }

                        $normalized = self::normalizePostalCodeFor($prefix, $get, $state);

                        if ($normalized !== $state) {
                            $set($prefix.'.postalCode', $normalized);
                        }

                        self::autoLookup($prefix, $get, $set);
                    }),
                TextInput::make($prefix.'.houseNumber')
                    ->label('Huisnummer')
                    ->required($required)
                    ->maxLength(10)
                    // Alleen cijfers in het huisnummer; letters horen in
                    // 'Toevoeging'. De mask blokkeert letters al bij het typen,
                    // de regex-regel vangt plak-/no-JS-invoer server-side af.
                    ->mask('9999999999')
                    ->rule('regex:/^[0-9]*$/')
                    // Autofill of plakken levert soms een (harde) spatie of een
                    // onzichtbaar teken rond het huisnummer op. Valideer en
                    // bewaar het huisnummer zonder die tekens, zodat " 42" niet
                    // als ongeldig huisnummer wordt geweigerd.
                    ->mutateStateForValidationUsing(fn (?string $state): ?string => self::normalizeHouseNumber($state))
                    ->dehydrateStateUsing(fn (?string $state): ?string => self::normalizeHouseNumber($state))
                    ->extraInputAttributes(['autocomplete' => 'address-line2', 'inputmode' => 'numeric'])
                    ->live(onBlur: true)
                    ->afterStateUpdated(function (Get $get, Set $set, ?string $state) use ($prefix) {
                        if (blank($state)) {
                            self::clearCoordinates($prefix, $set);

                            return;
                        }

                        self::autoLookup($prefix, $get, $set);
                    }),
                TextInput::make($prefix.'.addition')
                    ->label('Toevoeging')
                    ->maxLength(10),
                TextInput::make($prefix.'.street')
                    ->label('Straat')
                    ->required($required)
                    ->maxLength(255)
                    ->autocomplete('street-address'),
                TextInput::make($prefix.'.city')
                    ->label('Woonplaats')
                    ->required($required)
                    ->maxLength(255)
                    ->autocomplete('address-level2'),
                Select::make($prefix.'.country')
                    ->label('Land')
                    ->options(self::COUNTRIES)
                    ->default('NLD')
                    ->required($required)
                    ->native(false)
                    ->live()
                    // Een waarde zonder bijpassende optie (lege string, alpha-2)
                    // rendert als een leeg veld, en `default()` grijpt niet in
                    // omdat het formulier met een expliciete waarde is gevuld.
                    // Normaliseren bij het hydrateren, zodat het formulier nooit
                    // opent met een land dat de Select niet kan tonen.
                    ->afterStateHydrated(fn (Select $component, mixed $state) => $component->state(self::normalizeCountry($state)))
                    ->extraInputAttributes(['autocomplete' => 'country']),
                ...self::getCoordinateFields($prefix, $showCoordinates, $coordinatesRequired),
                ...self::getLookupTrackingFields($prefix),
            ])
            ->columns(3)
            ->columnSpanFull();
    }

    /**
     * Get coordinate fields based on visibility setting.
     *
     * @return array<int, Hidden|TextInput>
     */
    private static function getCoordinateFields(string $prefix, bool $showCoordinates, bool $coordinatesRequired = false): array
    {
        if ($showCoordinates) {
            return [
                Hidden::make($prefix.'.latitude')->required($coordinatesRequired),
                Hidden::make($prefix.'.longitude')->required($coordinatesRequired),
                TextInput::make($prefix.'.coordinates')
                    ->label('GPS locatie')
                    ->placeholder('52.123456, 4.123456')
                    ->required($coordinatesRequired)
                    ->columnSpan(2)
                    ->dehydrated(false)
                    ->afterStateHydrated(function (TextInput $component, Get $get) use ($prefix) {
                        $lat = $get($prefix.'.latitude');
                        $lng = $get($prefix.'.longitude');
                        if ($lat && $lng) {
                            $component->state($lat.', '.$lng);
                        }
                    })
                    ->live(onBlur: true)
                    ->afterStateUpdated(function (Set $set, ?string $state) use ($prefix) {
                        if (blank($state)) {
                            $set($prefix.'.latitude', null);
                            $set($prefix.'.longitude', null);

                            return;
                        }
                        $parts = array_map('trim', explode(',', $state));
                        $set($prefix.'.latitude', $parts[0]);
                        $set($prefix.'.longitude', $parts[1] ?? null);
                    })
                    ->suffixAction(
                        Action::make('fetchCoordinates')
                            ->icon('heroicon-m-map-pin')
                            ->tooltip('Haal GPS locatie op uit het adres')
                            ->action(function (Get $get, Set $set) use ($prefix) {
                                $result = app(PostcodeLookupService::class)->geocodeCoordinates([
                                    'street' => $get($prefix.'.street'),
                                    'houseNumber' => $get($prefix.'.houseNumber'),
                                    'addition' => $get($prefix.'.addition'),
                                    'postalCode' => $get($prefix.'.postalCode'),
                                    'city' => $get($prefix.'.city'),
                                    'country' => self::normalizeCountry($get($prefix.'.country')),
                                ]);

                                if ($result === null) {
                                    return;
                                }

                                $set($prefix.'.latitude', $result['latitude']);
                                $set($prefix.'.longitude', $result['longitude']);
                                $set($prefix.'.coordinates', $result['latitude'].', '.$result['longitude']);
                            })
                    ),
            ];
        }

        return [
            Hidden::make($prefix.'.latitude'),
            Hidden::make($prefix.'.longitude'),
        ];
    }

    /**
     * Remember which street and city the last successful lookup filled in, so
     * a lookup that finds nothing can clear exactly those and leave what the
     * customer typed alone. Not dehydrated: these never reach the caller's
     * payload.
     *
     * @return array<int, Hidden>
     */
    private static function getLookupTrackingFields(string $prefix): array
    {
        return [
            Hidden::make($prefix.'.lookupStreet')->dehydrated(false),
            Hidden::make($prefix.'.lookupCity')->dehydrated(false),
        ];
    }

    /**
     * Whether the given value is a complete Dutch postal code.
     *
     * Delegates to the lookup service, which decides on the same rule whether
     * it can resolve an address: the postcode rule on the field, the automatic
     * lookup and the "fetch coordinates" button must not disagree about what
     * counts as a complete postcode.
     */
    public static function isCompleteDutchPostalCode(?string $value): bool
    {
        return PostcodeLookupService::isCompleteDutchPostalCode($value);
    }

    /**
     * Strip every kind of whitespace and invisible character from a house
     * number. Delegates to the lookup service, so the field and the lookup
     * read the same number.
     */
    public static function normalizeHouseNumber(?string $value): ?string
    {
        return PostcodeLookupService::normalizeHouseNumber($value);
    }

    /**
     * Normalise the postcode for the country currently selected in this
     * address group.
     */
    private static function normalizePostalCodeFor(string $prefix, Get $get, ?string $state): ?string
    {
        return PostcodeLookupService::normalizePostalCode($state, self::normalizeCountry($get($prefix.'.country')));
    }

    /**
     * Clear the fields that are populated by the postcode/house-number lookup
     * so a cleared postcode doesn't leave a stale street/city behind.
     */
    private static function clearLookupResults(string $prefix, Set $set): void
    {
        $set($prefix.'.street', null);
        $set($prefix.'.city', null);
        self::clearCoordinates($prefix, $set);
        self::forgetLookupResult($prefix, $set);
    }

    /**
     * Clear the street and city a previous lookup filled in, after a lookup
     * for the changed address found nothing. Without this, changing a known
     * house number into a non-existent one kept the old street and city, and
     * that address was saved. A street or city the customer typed or edited
     * themselves no longer matches the remembered value and stays.
     */
    private static function clearPreviousLookupResult(string $prefix, Get $get, Set $set): void
    {
        $lookupStreet = $get($prefix.'.lookupStreet');
        $lookupCity = $get($prefix.'.lookupCity');

        if (filled($lookupStreet) && $get($prefix.'.street') === $lookupStreet) {
            $set($prefix.'.street', null);
        }

        if (filled($lookupCity) && $get($prefix.'.city') === $lookupCity) {
            $set($prefix.'.city', null);
        }

        self::forgetLookupResult($prefix, $set);
    }

    private static function forgetLookupResult(string $prefix, Set $set): void
    {
        $set($prefix.'.lookupStreet', null);
        $set($prefix.'.lookupCity', null);
    }

    /**
     * Clear only the GPS coordinates, e.g. when the house number is cleared:
     * the street and city stay valid, but the precise location does not.
     */
    private static function clearCoordinates(string $prefix, Set $set): void
    {
        $set($prefix.'.latitude', null);
        $set($prefix.'.longitude', null);
        $set($prefix.'.coordinates', null);
    }

    /**
     * Fill the GPS coordinates from a lookup result. Coordinates without a
     * complete lat/lng pair are cleared instead, so a changed address never
     * keeps the GPS location of the previous address.
     */
    private static function setCoordinates(string $prefix, Set $set, ?string $latitude, ?string $longitude): void
    {
        if (blank($latitude) || blank($longitude)) {
            self::clearCoordinates($prefix, $set);

            return;
        }

        $set($prefix.'.latitude', $latitude);
        $set($prefix.'.longitude', $longitude);
        $set($prefix.'.coordinates', $latitude.', '.$longitude);
    }

    /**
     * Auto-lookup address when both postalCode and houseNumber are filled.
     * Works for all supported countries.
     *
     * Street, city and GPS coordinates come from the lookup result. When the
     * lookup fails (or returns no coordinates) the GPS fields are cleared, so
     * the coordinates of a previously entered address never linger. A failed
     * lookup also clears the street and city an earlier lookup filled in.
     */
    private static function autoLookup(string $prefix, Get $get, Set $set): void
    {
        $country = self::normalizeCountry($get($prefix.'.country'));

        $postalCode = $get($prefix.'.postalCode');
        $houseNumber = (string) self::normalizeHouseNumber((string) $get($prefix.'.houseNumber'));

        // Alleen zoeken als beide velden gevuld zijn. Niet met `!`: huisnummer
        // "0" is falsy in PHP en werd zo stil overgeslagen, zonder melding en
        // met de straat en plaats van het vorige huisnummer nog ingevuld.
        if (blank($postalCode) || blank($houseNumber)) {
            return;
        }

        // Een onvolledige Nederlandse postcode (zonder de 2 letters) zou een
        // fuzzy match en daarmee een verkeerde straat opleveren; sla de lookup
        // dan over tot de postcode compleet is.
        if ($country === 'NLD' && ! self::isCompleteDutchPostalCode((string) $postalCode)) {
            return;
        }

        $result = app(PostcodeLookupService::class)->lookup($postalCode, $houseNumber, $country);

        if (! $result) {
            self::clearCoordinates($prefix, $set);
            self::clearPreviousLookupResult($prefix, $get, $set);

            return;
        }

        $set($prefix.'.street', $result['street']);
        $set($prefix.'.city', $result['city']);
        $set($prefix.'.lookupStreet', $result['street']);
        $set($prefix.'.lookupCity', $result['city']);
        self::setCoordinates($prefix, $set, $result['latitude'] ?? null, $result['longitude'] ?? null);
    }
}
