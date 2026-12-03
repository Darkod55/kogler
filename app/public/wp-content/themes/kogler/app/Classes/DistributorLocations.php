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

        protected function __construct()
        {
            add_action('init', [$this, 'register'], 0);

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
