<?php

namespace App;

/**
 * Distributor branches.
 *
 * One distributor_location post is one physical branch. The distributor
 * taxonomy holds the distributor groups. The import command matches an
 * existing branch on the source_row field, so running it twice updates
 * instead of duplicating. map_location is left empty; this step does not
 * geocode.
 */
if (! class_exists(__NAMESPACE__ . '\\DistributorLocations')) {
    class DistributorLocations
    {
        public const POST_TYPE = 'distributor_location';

        public const TAXONOMY = 'distributor';

        /**
         * @var array<int, string>
         */
        private const CSV_COLUMNS = [
            'row',
            'title',
            'distributor',
            'location_name',
            'street_address',
            'city',
            'state',
            'zip',
            'phone',
            'type',
            'import_notes',
        ];

        private static $instance;

        private bool $frontBlocked = false;

        protected function __construct()
        {
            add_action('init', [$this, 'register'], 0);
            add_filter('rest_pre_dispatch', [$this, 'guardRest'], 10, 3);
            add_action('template_redirect', [$this, 'blockFrontEnd']);
            add_action('pre_get_posts', [$this, 'keepOutOfSearch']);
            add_filter('wp_robots', [$this, 'robots']);
            add_filter('wp_sitemaps_post_types', [$this, 'dropPostTypeFromSitemaps']);
            add_filter('wp_sitemaps_taxonomies', [$this, 'dropTaxonomyFromSitemaps']);
            add_filter('rank_math/sitemap/exclude_post_type', [$this, 'excludeFromRankMath'], 10, 2);
            add_filter('rank_math/sitemap/exclude_taxonomy', [$this, 'excludeTaxonomyFromRankMath'], 10, 2);

            if (defined('WP_CLI') && WP_CLI) {
                \WP_CLI::add_command('kogler import-distributors', [$this, 'import'], [
                    'shortdesc' => 'Create or update distributor locations from a CSV.',
                    'synopsis' => [
                        [
                            'type' => 'positional',
                            'name' => 'csv',
                            'description' => 'Path to the CSV. Columns: row, title, distributor, location_name, street_address, city, state, zip, phone, type, import_notes.',
                            'optional' => false,
                        ],
                        [
                            'type' => 'flag',
                            'name' => 'dry-run',
                            'description' => 'Report what would be created or updated without writing.',
                            'optional' => true,
                        ],
                    ],
                ]);
            }
        }

        public static function instance(): self
        {
            if (! (self::$instance instanceof self)) {
                self::$instance = new self;
            }

            return self::$instance;
        }

        public function register(): void
        {
            register_post_type(self::POST_TYPE, [
                'labels' => [
                    'name' => __('Distributor Locations', 'sage'),
                    'singular_name' => __('Distributor Location', 'sage'),
                    'add_new_item' => __('Add New Distributor Location', 'sage'),
                    'edit_item' => __('Edit Distributor Location', 'sage'),
                    'new_item' => __('New Distributor Location', 'sage'),
                    'view_item' => __('View Distributor Location', 'sage'),
                    'search_items' => __('Search Distributor Locations', 'sage'),
                    'not_found' => __('No distributor locations found.', 'sage'),
                    'not_found_in_trash' => __('No distributor locations found in Trash.', 'sage'),
                    'all_items' => __('All Distributor Locations', 'sage'),
                    'menu_name' => __('Distributor Locations', 'sage'),
                ],
                'public' => false,
                'publicly_queryable' => false,
                'exclude_from_search' => true,
                'show_ui' => true,
                'show_in_menu' => true,
                'show_in_rest' => true,
                'has_archive' => false,
                'rewrite' => false,
                'query_var' => false,
                'supports' => ['title'],
                'menu_icon' => 'dashicons-location-alt',
            ]);

            register_taxonomy(self::TAXONOMY, [self::POST_TYPE], [
                'labels' => [
                    'name' => __('Distributors', 'sage'),
                    'singular_name' => __('Distributor', 'sage'),
                    'search_items' => __('Search Distributors', 'sage'),
                    'all_items' => __('All Distributors', 'sage'),
                    'parent_item' => __('Parent Distributor', 'sage'),
                    'parent_item_colon' => __('Parent Distributor:', 'sage'),
                    'edit_item' => __('Edit Distributor', 'sage'),
                    'update_item' => __('Update Distributor', 'sage'),
                    'add_new_item' => __('Add New Distributor', 'sage'),
                    'new_item_name' => __('New Distributor Name', 'sage'),
                    'menu_name' => __('Distributors', 'sage'),
                ],
                'hierarchical' => true,
                'public' => false,
                'show_ui' => true,
                'show_admin_column' => true,
                'show_in_rest' => true,
                'rewrite' => false,
                'query_var' => false,
            ]);
        }

        /**
         * Published branches for the finder. import_notes and source_row stay off the page.
         *
         * @return array{key: string, locations: array<int, array<string, mixed>>, states: array<int, string>, distributors: array<int, string>}
         */
        public function finderData(): array
        {
            $locations = [];

            if (function_exists('get_posts')) {
                $posts = get_posts([
                    'post_type' => self::POST_TYPE,
                    'post_status' => 'publish',
                    'posts_per_page' => -1,
                    'orderby' => 'ID',
                    'order' => 'ASC',
                    'no_found_rows' => true,
                    'update_post_term_cache' => true,
                    'suppress_filters' => true,
                ]);

                $ids = [];

                foreach ($posts as $post) {
                    if ($post instanceof \WP_Post) {
                        $ids[] = (int) $post->ID;
                    }
                }

                $groupsByPost = $this->groupsByPost($ids);

                foreach ($posts as $post) {
                    if (! $post instanceof \WP_Post) {
                        continue;
                    }

                    $id = (int) $post->ID;
                    $map = $this->rawField($id, 'map_location');
                    $lat = null;
                    $lng = null;

                    if (is_array($map)) {
                        $lat = $map['lat'] ?? null;
                        $lng = $map['lng'] ?? null;
                    }

                    $locations[] = self::presentLocation([
                        'id' => $id,
                        'name' => $this->rawField($id, 'location_name') ?: $post->post_title,
                        'groups' => $groupsByPost[$id] ?? [],
                        'street' => $this->rawField($id, 'street_address'),
                        'city' => $this->rawField($id, 'city'),
                        'state' => $this->rawField($id, 'state'),
                        'zip' => $this->rawField($id, 'zip'),
                        'phone' => $this->rawField($id, 'phone'),
                        'lat' => $lat,
                        'lng' => $lng,
                    ]);
                }
            }

            usort($locations, function (array $a, array $b): int {
                return [$a['distributor'], $a['name'], $a['city']] <=> [$b['distributor'], $b['name'], $b['city']];
            });

            $states = [];
            $distributors = $this->distributorNames();

            foreach ($locations as $location) {
                if ($location['state'] !== '') {
                    $states[$location['state']] = $location['state'];
                }
            }

            $states = array_values($states);
            usort($states, 'strnatcasecmp');

            return [
                'key' => $this->mapsKey(),
                'locations' => $locations,
                'states' => $states,
                'distributors' => $distributors,
            ];
        }

        /**
         * @param  array{id?: int, name?: string, groups?: array<int, string>, street?: string, city?: string, state?: string, zip?: string, phone?: string, lat?: mixed, lng?: mixed}  $input
         * @return array{id: int, distributor: string, groups: array<int, string>, name: string, street: string, city: string, state: string, zip: string, address: string, phone: string, tel: string, lat: float|null, lng: float|null, directions: string}
         */
        public static function presentLocation(array $input): array
        {
            $groups = [];

            foreach ($input['groups'] ?? [] as $group) {
                $name = self::plainText((string) $group);

                if ($name !== '' && ! in_array($name, $groups, true)) {
                    $groups[] = $name;
                }
            }

            usort($groups, 'strnatcasecmp');

            $street = self::plainText((string) ($input['street'] ?? ''));
            $city = self::plainText((string) ($input['city'] ?? ''));
            $state = self::plainText((string) ($input['state'] ?? ''));
            $zip = trim((string) ($input['zip'] ?? ''));
            $phone = self::plainText((string) ($input['phone'] ?? ''));
            $lat = self::coordinate($input['lat'] ?? null, -90, 90);
            $lng = self::coordinate($input['lng'] ?? null, -180, 180);
            $locality = trim($state . ($state !== '' && $zip !== '' ? ' ' : '') . $zip);
            $cityLine = implode(', ', array_values(array_filter([$city, $locality], static fn (string $part): bool => $part !== '')));
            $address = implode(', ', array_values(array_filter([$street, $cityLine], static fn (string $part): bool => $part !== '')));
            $destination = ($lat !== null && $lng !== null) ? $lat . ',' . $lng : $address;

            return [
                'id' => (int) ($input['id'] ?? 0),
                'distributor' => implode(', ', $groups),
                'groups' => $groups,
                'name' => self::plainText((string) ($input['name'] ?? '')),
                'street' => $street,
                'city' => $city,
                'state' => $state,
                'zip' => $zip,
                'address' => $address,
                'phone' => $phone,
                'tel' => self::telHref($phone),
                'lat' => $lat,
                'lng' => $lng,
                'directions' => $destination === '' ? '' : 'https://www.google.com/maps/dir/?api=1&destination=' . rawurlencode($destination),
            ];
        }

        /**
         * Anonymous visitors cannot read locations or distributor terms.
         * Logged-in editors still can, which is what wp-admin uses.
         *
         * @param  mixed  $result
         * @param  mixed  $server
         * @param  mixed  $request
         * @return mixed
         */
        public function guardRest($result, $server, $request)
        {
            unset($server);

            if ($result !== null || ! is_object($request) || ! method_exists($request, 'get_route')) {
                return $result;
            }

            if (! $this->isDistributorRestRoute((string) $request->get_route())) {
                return $result;
            }

            if (is_user_logged_in() && current_user_can('edit_posts')) {
                return $result;
            }

            $status = is_user_logged_in() ? 403 : 401;

            return new \WP_Error(
                'rest_forbidden',
                __('Sorry, you are not allowed to do that.', 'sage'),
                ['status' => $status]
            );
        }

        public function blockFrontEnd(): void
        {
            if (is_admin()) {
                return;
            }

            $blocked = (function_exists('is_singular') && is_singular(self::POST_TYPE))
                || (function_exists('is_tax') && is_tax(self::TAXONOMY));

            if (! $blocked) {
                return;
            }

            $this->frontBlocked = true;

            if (isset($GLOBALS['wp_query']) && $GLOBALS['wp_query'] instanceof \WP_Query) {
                $GLOBALS['wp_query']->set_404();
            }

            status_header(404);
            nocache_headers();

            if (! headers_sent()) {
                header('X-Robots-Tag: noindex, nofollow', true);
            }
        }

        /**
         * @param  \WP_Query  $query
         */
        public function keepOutOfSearch($query): void
        {
            if (is_admin() || ! $query instanceof \WP_Query || ! $query->is_search()) {
                return;
            }

            $postType = $query->get('post_type');

            if ($postType === 'any') {
                $allowed = get_post_types(['exclude_from_search' => false]);
                unset($allowed[self::POST_TYPE]);
                $query->set('post_type', array_values($allowed));

                return;
            }

            if ($postType === self::POST_TYPE) {
                $query->set('post__in', [0]);

                return;
            }

            if (is_array($postType) && in_array(self::POST_TYPE, $postType, true)) {
                $query->set('post_type', array_values(array_diff($postType, [self::POST_TYPE])));
            }
        }

        /**
         * @param  array<string, bool|string>  $robots
         * @return array<string, bool|string>
         */
        public function robots(array $robots): array
        {
            if ($this->frontBlocked) {
                $robots['noindex'] = true;
                $robots['nofollow'] = true;
            }

            return $robots;
        }

        /**
         * @param  array<string, \WP_Post_Type>  $postTypes
         * @return array<string, \WP_Post_Type>
         */
        public function dropPostTypeFromSitemaps(array $postTypes): array
        {
            unset($postTypes[self::POST_TYPE]);

            return $postTypes;
        }

        /**
         * @param  array<string, \WP_Taxonomy>  $taxonomies
         * @return array<string, \WP_Taxonomy>
         */
        public function dropTaxonomyFromSitemaps(array $taxonomies): array
        {
            unset($taxonomies[self::TAXONOMY]);

            return $taxonomies;
        }

        /**
         * Rank Math passes either (false, post type) or the post-type list.
         *
         * @param  mixed  $exclude
         * @param  mixed  $type
         * @return mixed
         */
        public function excludeFromRankMath($exclude, $type = null)
        {
            return $this->excludeRankMathObject($exclude, $type, self::POST_TYPE);
        }

        /**
         * @param  mixed  $exclude
         * @param  mixed  $type
         * @return mixed
         */
        public function excludeTaxonomyFromRankMath($exclude, $type = null)
        {
            return $this->excludeRankMathObject($exclude, $type, self::TAXONOMY);
        }

        /**
         * @param  array<int, int>  $ids
         * @return array<int, array<int, string>>
         */
        private function groupsByPost(array $ids): array
        {
            $grouped = [];

            if ($ids === [] || ! function_exists('wp_get_object_terms')) {
                return $grouped;
            }

            $terms = wp_get_object_terms($ids, self::TAXONOMY, ['fields' => 'all_with_object_id']);

            if (! is_array($terms)) {
                return $grouped;
            }

            foreach ($terms as $term) {
                if (! is_object($term) || ! isset($term->object_id, $term->name)) {
                    continue;
                }

                $grouped[(int) $term->object_id][] = (string) $term->name;
            }

            return $grouped;
        }

        /**
         * @return array<int, string>
         */
        private function distributorNames(): array
        {
            if (! function_exists('get_terms')) {
                return [];
            }

            $terms = get_terms([
                'taxonomy' => self::TAXONOMY,
                'hide_empty' => false,
            ]);

            if (! is_array($terms)) {
                return [];
            }

            $names = [];

            foreach ($terms as $term) {
                if (! is_object($term) || ! isset($term->name)) {
                    continue;
                }

                $name = self::plainText((string) $term->name);

                if ($name !== '') {
                    $names[$name] = $name;
                }
            }

            $names = array_values($names);
            usort($names, 'strnatcasecmp');

            return $names;
        }

        private function mapsKey(): string
        {
            $key = '';

            if (function_exists('acf_get_setting')) {
                $key = trim((string) acf_get_setting('google_api_key'));
            }

            if ($key === '' && function_exists('get_option')) {
                $key = trim((string) get_option('acf_google_api_key'));
            }

            return $key;
        }

        /**
         * @return mixed
         */
        private function rawField(int $postId, string $name)
        {
            if (function_exists('get_field')) {
                $value = get_field($name, $postId);

                if ($value !== null && $value !== false && $value !== '') {
                    return $value;
                }
            }

            if (! function_exists('get_post_meta')) {
                return '';
            }

            return get_post_meta($postId, $name, true);
        }

        private function isDistributorRestRoute(string $route): bool
        {
            $bases = [
                '/wp/v2/' . self::POST_TYPE,
                '/wp/v2/' . self::TAXONOMY,
                '/acf/v3/' . self::POST_TYPE,
                '/acf/v3/' . self::TAXONOMY,
            ];

            foreach ($bases as $base) {
                if ($route === $base || str_starts_with($route, $base . '/')) {
                    return true;
                }
            }

            return false;
        }

        /**
         * @param  mixed  $exclude
         * @param  mixed  $type
         * @return mixed
         */
        private function excludeRankMathObject($exclude, $type, string $name)
        {
            if (is_array($exclude) && $type === null) {
                unset($exclude[$name]);

                return $exclude;
            }

            if ($type === $name || $exclude === $name) {
                return true;
            }

            return $exclude;
        }

        private static function plainText(string $value): string
        {
            $value = trim($value);

            for ($i = 0; $i < 2; $i++) {
                $decoded = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');

                if ($decoded === $value) {
                    break;
                }

                $value = $decoded;
            }

            $value = function_exists('wp_strip_all_tags') ? wp_strip_all_tags($value) : strip_tags($value);

            return trim($value);
        }

        private static function coordinate(mixed $value, float $min, float $max): ?float
        {
            if ($value === null || $value === '' || $value === false) {
                return null;
            }

            if (! is_numeric($value)) {
                return null;
            }

            $number = (float) $value;

            if (! is_finite($number) || $number < $min || $number > $max) {
                return null;
            }

            return $number;
        }

        private static function telHref(string $phone): string
        {
            $digits = preg_replace('/\D+/', '', $phone) ?? '';

            if ($digits === '') {
                return '';
            }

            if (strlen($digits) === 10) {
                return '+1' . $digits;
            }

            if (strlen($digits) === 11 && str_starts_with($digits, '1')) {
                return '+' . $digits;
            }

            return '+' . $digits;
        }

        /**
         * wp kogler import-distributors <csv> [--dry-run]
         *
         * @param  array<int, string>  $args
         * @param  array<string, mixed>  $assocArgs
         */
        public function import(array $args, array $assocArgs): void
        {
            $dryRun = $this->flag($assocArgs, 'dry-run');

            if (count($args) !== 1) {
                \WP_CLI::error('Usage: wp kogler import-distributors <csv> [--dry-run]');
            }

            if (! $dryRun && ! function_exists('update_field')) {
                \WP_CLI::error('ACF is required. update_field() is not available.');
            }

            $path = $args[0];

            if (! is_readable($path)) {
                \WP_CLI::error('CSV not found or not readable: ' . $path);
            }

            $handle = fopen($path, 'rb');

            if ($handle === false) {
                \WP_CLI::error('Could not open ' . $path);
            }

            $header = fgetcsv($handle);

            if (! is_array($header)) {
                fclose($handle);
                \WP_CLI::error('The CSV has no header row.');
            }

            $columns = $this->headerMap($header);

            if (isset($columns['error'])) {
                fclose($handle);
                \WP_CLI::error($columns['error']);
            }

            $created = 0;
            $updated = 0;
            $termsCreated = 0;
            $skipped = [];
            $seenRows = [];
            $pendingTerms = [];
            $line = 1;

            while (($data = fgetcsv($handle)) !== false) {
                $line++;

                if ($this->rowIsBlank($data)) {
                    continue;
                }

                $record = $this->record($data, $columns);
                $rowLabel = $record['row'] > 0 ? 'row ' . $record['row'] : 'line ' . $line;

                if ($record['error'] !== '') {
                    $skipped[] = $rowLabel . ': ' . $record['error'];
                    \WP_CLI::log('Skipped ' . $rowLabel . ': ' . $record['error']);

                    continue;
                }

                if (isset($seenRows[$record['row']])) {
                    $reason = 'duplicate row in this file';
                    $skipped[] = $rowLabel . ': ' . $reason;
                    \WP_CLI::log('Skipped ' . $rowLabel . ': ' . $reason);

                    continue;
                }

                $seenRows[$record['row']] = true;
                $existing = $this->findBySourceRow($record['row']);
                $termState = $this->termState($record['distributor'], $pendingTerms);
                $action = $existing === [] ? 'create' : 'update';
                $quoted = '"' . $record['title'] . '"';

                if ($dryRun) {
                    if ($termState === 'new') {
                        $termsCreated++;
                        $pendingTerms[$record['distributor']] = true;
                    }

                    if ($action === 'create') {
                        $created++;
                        \WP_CLI::log('Would create ' . $quoted . ' (row ' . $record['row'] . ', ' . $record['distributor'] . ')');
                    } else {
                        $updated++;
                        \WP_CLI::log('Would update #' . $existing[0] . ' ' . $quoted . ' (row ' . $record['row'] . ', ' . $record['distributor'] . ')');

                        if (count($existing) > 1) {
                            \WP_CLI::warning('Row ' . $record['row'] . ' matches more than one location. The oldest, #' . $existing[0] . ', would be updated.');
                        }
                    }

                    continue;
                }

                $termId = $this->ensureTerm($record['distributor'], $termsCreated);

                if ($termId === 0) {
                    $reason = 'could not create distributor “' . $record['distributor'] . '”';
                    $skipped[] = $rowLabel . ': ' . $reason;
                    \WP_CLI::log('Skipped ' . $rowLabel . ': ' . $reason);

                    continue;
                }

                $postId = $this->savePost($existing[0] ?? 0, $record['title']);

                if ($postId === 0) {
                    $reason = 'could not save the location';
                    $skipped[] = $rowLabel . ': ' . $reason;
                    \WP_CLI::log('Skipped ' . $rowLabel . ': ' . $reason);

                    continue;
                }

                $this->saveFields($postId, $record);
                $assigned = wp_set_object_terms($postId, [$termId], self::TAXONOMY, false);

                if (is_wp_error($assigned)) {
                    \WP_CLI::warning($assigned->get_error_message());
                }

                if ($action === 'create') {
                    $created++;
                    \WP_CLI::log('Created #' . $postId . ' ' . $quoted . ' (row ' . $record['row'] . ', ' . $record['distributor'] . ')');
                } else {
                    $updated++;
                    \WP_CLI::log('Updated #' . $postId . ' ' . $quoted . ' (row ' . $record['row'] . ', ' . $record['distributor'] . ')');

                    if (count($existing) > 1) {
                        \WP_CLI::warning('Row ' . $record['row'] . ' matches more than one location. Updated the oldest, #' . $postId . '.');
                    }
                }
            }

            fclose($handle);
            $this->report($dryRun, $created, $updated, $termsCreated, $skipped);
        }

        /**
         * @param  array<string, mixed>  $assocArgs
         */
        private function flag(array $assocArgs, string $name): bool
        {
            if (function_exists('WP_CLI\\Utils\\get_flag_value')) {
                return (bool) \WP_CLI\Utils\get_flag_value($assocArgs, $name, false);
            }

            return isset($assocArgs[$name]) && $assocArgs[$name] !== false;
        }

        /**
         * @param  array<int, string|null>  $header
         * @return array{error?: string, map?: array<string, int>}
         */
        private function headerMap(array $header): array
        {
            $map = [];

            foreach ($header as $index => $label) {
                $name = trim((string) $label);

                if ($index === 0) {
                    $name = preg_replace('/^\xEF\xBB\xBF/', '', $name) ?? $name;
                }

                if ($name === '') {
                    continue;
                }

                if (isset($map[$name])) {
                    return ['error' => 'The CSV header repeats the column “' . $name . '”.'];
                }

                $map[$name] = $index;
            }

            $missing = array_values(array_diff(self::CSV_COLUMNS, array_keys($map)));

            if ($missing !== []) {
                return ['error' => 'The CSV is missing columns: ' . implode(', ', $missing) . '.'];
            }

            return ['map' => $map];
        }

        /**
         * @param  array<int, string|null>  $data
         */
        private function rowIsBlank(array $data): bool
        {
            foreach ($data as $value) {
                if (trim((string) $value) !== '') {
                    return false;
                }
            }

            return true;
        }

        /**
         * @param  array<int, string|null>  $data
         * @param  array{map: array<string, int>}  $columns
         * @return array{row: int, title: string, distributor: string, location_name: string, street_address: string, city: string, state: string, zip: string, phone: string, type: string, import_notes: string, error: string}
         */
        private function record(array $data, array $columns): array
        {
            $value = function (string $name) use ($data, $columns): string {
                $index = $columns['map'][$name];
                $cell = $data[$index] ?? '';

                return trim((string) $cell);
            };

            $rowText = $value('row');
            $row = preg_match('/^[1-9][0-9]*$/', $rowText) === 1 ? (int) $rowText : 0;
            $title = $value('title');
            $distributor = $value('distributor');
            $error = '';

            if ($row === 0) {
                $error = 'row is not a positive integer';
            } elseif ($title === '') {
                $error = 'missing title';
            } elseif ($distributor === '') {
                $error = 'missing distributor';
            }

            return [
                'row' => $row,
                'title' => $title,
                'distributor' => $distributor,
                'location_name' => $value('location_name'),
                'street_address' => $value('street_address'),
                'city' => $value('city'),
                'state' => $this->stateCode($value('state')),
                'zip' => $value('zip'),
                'phone' => $value('phone'),
                'type' => $value('type'),
                'import_notes' => $value('import_notes'),
                'error' => $error,
            ];
        }

        /**
         * A two-letter code is stored uppercase. Anything else is kept as entered.
         */
        private function stateCode(string $state): string
        {
            if (preg_match('/^[A-Za-z]{2}$/', $state) === 1) {
                return strtoupper($state);
            }

            return $state;
        }

        /**
         * @return array<int, int>
         */
        private function findBySourceRow(int $row): array
        {
            $ids = get_posts([
                'post_type' => self::POST_TYPE,
                'post_status' => 'any',
                'posts_per_page' => 2,
                'fields' => 'ids',
                'orderby' => 'ID',
                'order' => 'ASC',
                'no_found_rows' => true,
                'update_post_meta_cache' => false,
                'update_post_term_cache' => false,
                'suppress_filters' => true,
                'meta_query' => [
                    [
                        'key' => 'source_row',
                        'value' => (string) $row,
                        'compare' => '=',
                    ],
                ],
            ]);

            return array_map('intval', is_array($ids) ? $ids : []);
        }

        /**
         * @param  array<string, bool>  $pendingTerms
         */
        private function termState(string $name, array $pendingTerms): string
        {
            if (isset($pendingTerms[$name])) {
                return 'pending';
            }

            $existing = term_exists($name, self::TAXONOMY);

            if ($existing === 0 || $existing === null || $existing === false) {
                return 'new';
            }

            return 'exists';
        }

        private function ensureTerm(string $name, int &$termsCreated): int
        {
            $existing = term_exists($name, self::TAXONOMY);

            if (is_array($existing)) {
                return (int) $existing['term_id'];
            }

            if (is_numeric($existing) && (int) $existing > 0) {
                return (int) $existing;
            }

            $created = wp_insert_term($name, self::TAXONOMY);

            if (is_wp_error($created)) {
                $again = term_exists($name, self::TAXONOMY);

                if (is_array($again)) {
                    return (int) $again['term_id'];
                }

                \WP_CLI::warning($created->get_error_message());

                return 0;
            }

            $termsCreated++;

            return (int) $created['term_id'];
        }

        private function savePost(int $existingId, string $title): int
        {
            if ($existingId > 0) {
                $result = wp_update_post([
                    'ID' => $existingId,
                    'post_title' => $title,
                ], true);

                if (is_wp_error($result)) {
                    \WP_CLI::warning($result->get_error_message());

                    return 0;
                }

                return $existingId;
            }

            $result = wp_insert_post([
                'post_type' => self::POST_TYPE,
                'post_status' => 'publish',
                'post_title' => $title,
            ], true);

            if (is_wp_error($result)) {
                \WP_CLI::warning($result->get_error_message());

                return 0;
            }

            return (int) $result;
        }

        /**
         * @param  array{row: int, location_name: string, street_address: string, city: string, state: string, zip: string, phone: string, type: string, import_notes: string}  $record
         */
        private function saveFields(int $postId, array $record): void
        {
            $fields = [
                'location_name' => $record['location_name'],
                'street_address' => $record['street_address'],
                'city' => $record['city'],
                'state' => $record['state'],
                'zip' => (string) $record['zip'],
                'phone' => $record['phone'],
                'location_type' => $record['type'],
                'import_notes' => $record['import_notes'],
                'source_row' => $record['row'],
            ];

            foreach ($fields as $name => $value) {
                update_field($name, $value, $postId);
            }
        }

        /**
         * @param  array<int, string>  $skipped
         */
        private function report(bool $dryRun, int $created, int $updated, int $termsCreated, array $skipped): void
        {
            if ($dryRun) {
                \WP_CLI::log('Dry run. No changes were written.');
            }

            \WP_CLI::log('Created: ' . $created);
            \WP_CLI::log('Updated: ' . $updated);
            \WP_CLI::log('Terms created: ' . $termsCreated);
            \WP_CLI::log('Skipped: ' . count($skipped));

            foreach ($skipped as $reason) {
                \WP_CLI::log('- ' . $reason);
            }

            if (! $dryRun) {
                \WP_CLI::success('Distributor import finished.');
            }
        }
    }

    DistributorLocations::instance();
}
