<?php
/**
 * WordPress Abilities API integration
 *
 * Registers abilities for reading and writing help docs, so that tools such as the
 * MCP Adapter (https://github.com/WordPress/mcp-adapter) can let AI agents write
 * documentation for a site.
 *
 * Abilities:
 * admin-help-docs/list-locations - Where a doc can be shown, and the fields each location accepts
 * admin-help-docs/list-docs      - Find docs
 * admin-help-docs/get-doc        - Read a single doc
 * admin-help-docs/create-doc     - Create a doc (as a draft by default)
 * admin-help-docs/update-doc     - Update a doc
 *
 * Requires WordPress 6.9+ (or the Abilities API plugin). On older versions nothing is registered.
 */

namespace PluginRx\AdminHelpDocs;

if ( ! defined( 'ABSPATH' ) ) exit;

class Abilities {

    /**
     * Ability category slug, also used as the ability namespace
     *
     * @var string
     */
    public const CATEGORY = 'admin-help-docs';


    /**
     * Statuses a doc can be saved with through the abilities
     *
     * @var array
     */
    public const STATUSES = [ 'draft', 'pending', 'publish', 'private' ];


    /**
     * The single instance of the class
     *
     * @var self|null
     */
    private static ?Abilities $instance = null;


    /**
     * Get the singleton instance
     *
     * @return self
     */
    public static function instance() : self {
        return self::$instance ??= new self();
    } // End instance()


    /**
     * Constructor
     */
    private function __construct() {
        if ( ! function_exists( 'wp_register_ability' ) ) {
            return;
        }

        add_action( 'wp_abilities_api_categories_init', [ $this, 'register_category' ] );
        add_action( 'wp_abilities_api_init', [ $this, 'register_abilities' ] );
    } // End __construct()


    /**
     * Whether the abilities are turned on. Checked when registering, so themes can use the filter.
     *
     * @return bool
     */
    public static function is_enabled() : bool {
        /**
         * Filter whether to register the plugin's abilities with the Abilities API
         *
         * @param bool $enabled Defaults to the "Enable AI Abilities" setting
         */
        return (bool) apply_filters( 'helpdocs_register_abilities', (bool) get_option( 'helpdocs_abilities', false ) );
    } // End is_enabled()


    /**
     * Register the ability category
     *
     * @return void
     */
    public function register_category() {
        if ( ! function_exists( 'wp_register_ability_category' ) || ! self::is_enabled() ) {
            return;
        }

        wp_register_ability_category( self::CATEGORY, [
            'label'       => __( 'Admin Help Docs', 'admin-help-docs' ),
            'description' => __( 'Read and write help documentation shown in the admin area.', 'admin-help-docs' ),
        ] );
    } // End register_category()


    /**
     * Register the abilities
     *
     * @return void
     */
    public function register_abilities() {
        if ( ! function_exists( 'wp_register_ability' ) || ! self::is_enabled() ) {
            return;
        }

        $read_annotations = [
            'readonly'    => true,
            'destructive' => false,
            'idempotent'  => true,
        ];

        wp_register_ability( self::CATEGORY . '/list-locations', [
            'label'               => __( 'List Help Doc Locations', 'admin-help-docs' ),
            'description'         => __( 'Lists where a help doc can be shown: the site locations (admin pages and other places), the page locations (where on the page), the fields each site location accepts, and the user roles and post types that docs can be limited to. Call this before creating or updating a doc. Admin menu pages are only listed when the admin menu has been built for the current user recently; to target any other admin page, use the "custom" site location with the page\'s full admin URL.', 'admin-help-docs' ),
            'category'            => self::CATEGORY,
            'output_schema'       => [
                'type'       => 'object',
                'properties' => [
                    'site_locations' => [
                        'type'  => 'array',
                        'items' => [
                            'type'       => 'object',
                            'properties' => [
                                'key'    => [ 'type' => 'string', 'description' => 'Value to use as site_location.' ],
                                'label'  => [ 'type' => 'string' ],
                                'fields' => [ 'type' => 'array', 'items' => [ 'type' => 'string' ], 'description' => 'Location fields this site location accepts. A field written as controller:value:field is only saved when the controller field has that value.' ],
                            ],
                        ],
                    ],
                    'page_locations' => [ 'type' => 'object', 'description' => 'Map of page_location values to labels.' ],
                    'roles'          => [ 'type' => 'object', 'description' => 'Map of role slugs (for view_roles) to role names.' ],
                    'post_types'     => [ 'type' => 'array', 'items' => [ 'type' => 'string' ], 'description' => 'Post types for the post_types field.' ],
                ],
            ],
            'execute_callback'    => [ $this, 'list_locations' ],
            'permission_callback' => [ $this, 'can_edit' ],
            'meta'                => $this->meta( $read_annotations ),
        ] );

        wp_register_ability( self::CATEGORY . '/list-docs', [
            'label'               => __( 'List Help Docs', 'admin-help-docs' ),
            'description'         => __( 'Lists help docs, without their content. Users who can edit docs see every doc; other users only see published docs they are allowed to view.', 'admin-help-docs' ),
            'category'            => self::CATEGORY,
            'input_schema'        => [
                'type'                 => 'object',
                'properties'           => [
                    'search'        => [ 'type' => 'string', 'description' => 'Search the title and content.' ],
                    'status'        => [ 'type' => 'string', 'enum' => array_merge( [ 'any' ], self::STATUSES ), 'default' => 'any' ],
                    'site_location' => [ 'type' => 'string', 'description' => 'Only docs shown at this site location (a key from admin-help-docs/list-locations).' ],
                    'folder'        => [ 'type' => 'string', 'description' => 'Only docs in this folder (name or slug).' ],
                    'per_page'      => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 20 ],
                    'page'          => [ 'type' => 'integer', 'minimum' => 1, 'default' => 1 ],
                ],
                'additionalProperties' => false,
                'default'              => [],
            ],
            'output_schema'       => [
                'type'       => 'object',
                'properties' => [
                    'docs'        => [ 'type' => 'array', 'items' => $this->doc_schema( false ) ],
                    'total'       => [ 'type' => 'integer' ],
                    'total_pages' => [ 'type' => 'integer' ],
                ],
            ],
            'execute_callback'    => [ $this, 'list_docs' ],
            'permission_callback' => [ $this, 'can_read' ],
            'meta'                => $this->meta( $read_annotations ),
        ] );

        wp_register_ability( self::CATEGORY . '/get-doc', [
            'label'               => __( 'Get Help Doc', 'admin-help-docs' ),
            'description'         => __( 'Gets a single help doc, including its content, locations and access settings.', 'admin-help-docs' ),
            'category'            => self::CATEGORY,
            'input_schema'        => [
                'type'                 => 'object',
                'properties'           => [
                    'id' => [ 'type' => 'integer', 'description' => 'The doc ID.' ],
                ],
                'required'             => [ 'id' ],
                'additionalProperties' => false,
            ],
            'output_schema'       => $this->doc_schema( true ),
            'execute_callback'    => [ $this, 'get_doc' ],
            'permission_callback' => [ $this, 'can_read_doc' ],
            'meta'                => $this->meta( $read_annotations ),
        ] );

        wp_register_ability( self::CATEGORY . '/create-doc', [
            'label'               => __( 'Create Help Doc', 'admin-help-docs' ),
            'description'         => __( 'Creates a help doc. Docs are saved as drafts unless a status is given, so a person can review them before they are shown. Use admin-help-docs/list-locations to find valid locations.', 'admin-help-docs' ),
            'category'            => self::CATEGORY,
            'input_schema'        => [
                'type'                 => 'object',
                'properties'           => $this->write_properties(),
                'required'             => [ 'title' ],
                'additionalProperties' => false,
            ],
            'output_schema'       => $this->doc_schema( true ),
            'execute_callback'    => [ $this, 'create_doc' ],
            'permission_callback' => [ $this, 'can_edit' ],
            'meta'                => $this->meta( [
                'readonly'    => false,
                'destructive' => false,
                'idempotent'  => false,
            ] ),
        ] );

        wp_register_ability( self::CATEGORY . '/update-doc', [
            'label'               => __( 'Update Help Doc', 'admin-help-docs' ),
            'description'         => __( 'Updates a help doc. Only the fields given are changed; locations, view_roles and folders replace the saved values when given.', 'admin-help-docs' ),
            'category'            => self::CATEGORY,
            'input_schema'        => [
                'type'                 => 'object',
                'properties'           => array_merge(
                    [ 'id' => [ 'type' => 'integer', 'description' => 'The doc ID.' ] ],
                    $this->write_properties()
                ),
                'required'             => [ 'id' ],
                'additionalProperties' => false,
            ],
            'output_schema'       => $this->doc_schema( true ),
            'execute_callback'    => [ $this, 'update_doc' ],
            'permission_callback' => [ $this, 'can_edit_doc' ],
            // Not marked destructive: core requires DELETE for abilities that are both destructive and idempotent
            'meta'                => $this->meta( [
                'readonly'    => false,
                'destructive' => false,
                'idempotent'  => true,
            ] ),
        ] );
    } // End register_abilities()


    /**
     * Ability meta shared by all abilities: exposed over REST and to the MCP Adapter
     *
     * @param array $annotations
     * @return array
     */
    private function meta( array $annotations ) : array {
        return [
            'show_in_rest' => true,
            'annotations'  => $annotations,
            'mcp'          => [
                'public' => true,
                'type'   => 'tool',
            ],
        ];
    } // End meta()


    /**
     * Input properties shared by create-doc and update-doc
     *
     * @return array
     */
    private function write_properties() : array {
        return [
            'title'      => [ 'type' => 'string', 'minLength' => 1, 'description' => 'The doc title.' ],
            'content'    => [ 'type' => 'string', 'description' => 'The doc content, as HTML.' ],
            'excerpt'    => [ 'type' => 'string', 'description' => 'A short description of the doc.' ],
            'status'     => [ 'type' => 'string', 'enum' => self::STATUSES, 'description' => 'Defaults to draft for new docs.' ],
            'locations'  => [
                'type'        => 'array',
                'description' => 'Where the doc is shown. A doc can be shown in several places.',
                'items'       => $this->location_schema(),
            ],
            'view_roles' => [
                'type'        => 'array',
                'items'       => [ 'type' => 'string' ],
                'description' => 'Role slugs allowed to view the doc. Empty uses the plugin\'s default access setting.',
            ],
            'api'        => [
                'type'        => 'string',
                'enum'        => [ 'default', 'yes', 'no' ],
                'description' => 'Whether the doc is available to other sites through the plugin\'s remote API. "default" uses the plugin setting.',
            ],
            'folders'    => [
                'type'        => 'array',
                'items'       => [ 'type' => 'string' ],
                'description' => 'Folder names. Folders that don\'t exist are created.',
            ],
        ];
    } // End write_properties()


    /**
     * Schema for a single location
     *
     * @return array
     */
    private function location_schema() : array {
        return [
            'type'                 => 'object',
            'properties'           => [
                'site_location_label' => [ 'type' => 'string', 'description' => 'Returned when reading a doc. Ignored when saving.' ],
                'site_location' => [ 'type' => 'string', 'description' => 'A site location key from admin-help-docs/list-locations, such as "main", "post.php" or "custom".' ],
                'page_location' => [ 'type' => 'string', 'enum' => array_merge( [ '' ], array_keys( HelpDocs::page_locations() ) ), 'description' => 'Where on the page the doc is shown.' ],
                'custom'        => [ 'type' => 'string', 'description' => 'For the "custom" site location: the full URL of the admin page.' ],
                'addt_params'   => [ 'type' => 'boolean', 'description' => 'For the "custom" site location: also match the URL when it has additional query parameters.' ],
                'post_types'    => [ 'type' => 'array', 'items' => [ 'type' => 'string' ], 'description' => 'For post.php and edit.php: limit the doc to these post types.' ],
                'order'         => [ 'type' => 'integer', 'description' => 'Sort order.' ],
                'toc'           => [ 'type' => 'boolean', 'description' => 'For the "main" site location: add the doc to the dashboard table of contents.' ],
                'css_selector'  => [ 'type' => 'string', 'description' => 'For the "element" page location: CSS selector of the element to show the doc next to.' ],
            ],
            'required'             => [ 'site_location' ],
            'additionalProperties' => false,
        ];
    } // End location_schema()


    /**
     * Output schema for a doc
     *
     * @param bool $full Whether the doc includes content and access settings
     * @return array
     */
    private function doc_schema( bool $full ) : array {
        $properties = [
            'id'        => [ 'type' => 'integer' ],
            'title'     => [ 'type' => 'string' ],
            'excerpt'   => [ 'type' => 'string' ],
            'status'    => [ 'type' => 'string' ],
            'modified'  => [ 'type' => 'string', 'description' => 'Last modified date (GMT, ISO 8601).' ],
            'locations' => [ 'type' => 'array', 'items' => [ 'type' => 'object' ] ],
            'folders'   => [ 'type' => 'array', 'items' => [ 'type' => 'string' ] ],
            'edit_url'  => [ 'type' => [ 'string', 'null' ] ],
        ];

        if ( $full ) {
            $properties[ 'content' ]    = [ 'type' => 'string' ];
            $properties[ 'view_roles' ] = [ 'type' => 'array', 'items' => [ 'type' => 'string' ] ];
            $properties[ 'api' ]        = [ 'type' => 'string' ];
        }

        return [
            'type'       => 'object',
            'properties' => $properties,
        ];
    } // End doc_schema()


    /**
     * Permission: the current user can manage help docs
     *
     * @return bool
     */
    public function can_edit() : bool {
        return current_user_can( 'edit_posts' ) && Helpers::user_can_edit();
    } // End can_edit()


    /**
     * Permission: the current user can edit the given doc
     *
     * @param array $input
     * @return bool
     */
    public function can_edit_doc( $input = [] ) : bool {
        if ( ! $this->can_edit() ) {
            return false;
        }

        // A missing doc is reported by update_doc() as not found
        $doc = $this->get_post( $input[ 'id' ] ?? 0 );
        return ! $doc || current_user_can( 'edit_post', $doc->ID );
    } // End can_edit_doc()


    /**
     * Permission: the current user can list help docs
     *
     * Any logged-in user can ask; list_docs() only returns the docs they are allowed to view.
     *
     * @return bool
     */
    public function can_read() : bool {
        return is_user_logged_in();
    } // End can_read()


    /**
     * Permission: the current user can view the given doc
     *
     * @param array $input
     * @return bool
     */
    public function can_read_doc( $input = [] ) : bool {
        if ( ! $this->can_read() ) {
            return false;
        }

        // A missing doc is reported by get_doc() as not found
        $doc = $this->get_post( $input[ 'id' ] ?? 0 );
        return ! $doc || $this->user_can_read_doc( $doc );
    } // End can_read_doc()


    /**
     * Whether the current user can read a doc
     *
     * @param \WP_Post $doc
     * @return bool
     */
    private function user_can_read_doc( \WP_Post $doc ) : bool {
        if ( $this->can_edit() ) {
            return current_user_can( 'read_post', $doc->ID );
        }

        return 'publish' === $doc->post_status && empty( $doc->post_password ) && Helpers::user_can_view( $doc->ID );
    } // End user_can_read_doc()


    /**
     * Execute: list the locations a doc can be shown at
     *
     * @return array
     */
    public function list_locations() : array {
        $site_locations = [];
        foreach ( HelpDocs::site_locations() as $key => $location ) {
            $site_locations[] = [
                'key'    => (string) $key,
                'label'  => wp_strip_all_tags( $location[ 'label' ] ?? (string) $key ),
                'fields' => array_values( $location[ 'fields' ] ?? [] ),
            ];
        }

        return [
            'site_locations' => $site_locations,
            'page_locations' => HelpDocs::page_locations(),
            'roles'          => wp_roles()->get_names(),
            'post_types'     => array_values( HelpDocs::post_types() ),
        ];
    } // End list_locations()


    /**
     * Execute: list docs
     *
     * @param array $input
     * @return array
     */
    public function list_docs( $input = [] ) : array {
        $input    = is_array( $input ) ? $input : [];
        $can_edit = $this->can_edit();
        $status   = $input[ 'status' ] ?? 'any';
        $per_page = max( 1, min( 100, intval( $input[ 'per_page' ] ?? 20 ) ) );
        $page     = max( 1, intval( $input[ 'page' ] ?? 1 ) );

        $query_args = [
            'post_type'      => HelpDocs::$post_type,
            'post_status'    => $can_edit ? ( 'any' === $status ? self::STATUSES : $status ) : 'publish',
            'posts_per_page' => -1,
            'orderby'        => 'title',
            'order'          => 'ASC',
        ];

        if ( ! empty( $input[ 'search' ] ) ) {
            $query_args[ 's' ] = sanitize_text_field( $input[ 'search' ] );
        }

        if ( ! empty( $input[ 'folder' ] ) ) {
            $folder = sanitize_text_field( $input[ 'folder' ] );
            $term   = get_term_by( 'slug', sanitize_title( $folder ), Folders::$taxonomy ) ?: get_term_by( 'name', $folder, Folders::$taxonomy );
            if ( ! $term ) {
                return [ 'docs' => [], 'total' => 0, 'total_pages' => 0 ];
            }
            $query_args[ 'tax_query' ] = [ [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
                'taxonomy' => Folders::$taxonomy,
                'field'    => 'term_id',
                'terms'    => $term->term_id,
            ] ];
        }

        $site_location = isset( $input[ 'site_location' ] ) ? base64_encode( sanitize_text_field( $input[ 'site_location' ] ) ) : null;

        // Locations are stored in a serialized array, and view access is checked per doc, so filter in PHP
        $docs = array_filter( get_posts( $query_args ), function( $doc ) use ( $site_location ) {
            if ( ! $this->user_can_read_doc( $doc ) ) {
                return false;
            }
            if ( null !== $site_location ) {
                $keys = wp_list_pluck( HelpDocs::get_locations( $doc->ID ), 'site_location' );
                if ( ! in_array( $site_location, $keys, true ) ) {
                    return false;
                }
            }
            return true;
        } );

        $total = count( $docs );
        $docs  = array_slice( array_values( $docs ), ( $page - 1 ) * $per_page, $per_page );

        return [
            'docs'        => array_map( fn( $doc ) => $this->prepare_doc( $doc, false ), $docs ),
            'total'       => $total,
            'total_pages' => (int) ceil( $total / $per_page ),
        ];
    } // End list_docs()


    /**
     * Execute: get a doc
     *
     * @param array $input
     * @return array|\WP_Error
     */
    public function get_doc( $input = [] ) {
        $doc = $this->get_post( $input[ 'id' ] ?? 0 );
        if ( ! $doc ) {
            return $this->not_found();
        }

        return $this->prepare_doc( $doc, true );
    } // End get_doc()


    /**
     * Execute: create a doc
     *
     * @param array $input
     * @return array|\WP_Error
     */
    public function create_doc( $input = [] ) {
        $input = is_array( $input ) ? $input : [];
        $input[ 'status' ] = $input[ 'status' ] ?? 'draft';

        $prepared = $this->prepare_write( $input );
        if ( is_wp_error( $prepared ) ) {
            return $prepared;
        }

        $post_id = wp_insert_post( wp_slash( array_merge( [
            'post_type'    => HelpDocs::$post_type,
            'post_content' => '',
        ], $prepared[ 'post' ] ) ), true );

        if ( is_wp_error( $post_id ) ) {
            return $post_id;
        }

        // New docs get the same defaults as docs saved from the edit screen
        $prepared[ 'meta' ] += [
            'helpdocs_locations'  => [],
            'helpdocs_view_roles' => [],
            'helpdocs_api'        => 'default',
        ];

        $this->save_doc( $post_id, $prepared );

        return $this->prepare_doc( get_post( $post_id ), true );
    } // End create_doc()


    /**
     * Execute: update a doc
     *
     * @param array $input
     * @return array|\WP_Error
     */
    public function update_doc( $input = [] ) {
        $input = is_array( $input ) ? $input : [];
        $doc   = $this->get_post( $input[ 'id' ] ?? 0 );
        if ( ! $doc ) {
            return $this->not_found();
        }

        $prepared = $this->prepare_write( $input, $doc->ID );
        if ( is_wp_error( $prepared ) ) {
            return $prepared;
        }

        if ( ! empty( $prepared[ 'post' ] ) ) {
            $result = wp_update_post( wp_slash( array_merge( [ 'ID' => $doc->ID ], $prepared[ 'post' ] ) ), true );
            if ( is_wp_error( $result ) ) {
                return $result;
            }
        }

        $this->save_doc( $doc->ID, $prepared );

        return $this->prepare_doc( get_post( $doc->ID ), true );
    } // End update_doc()


    /**
     * Validate write input and split it into post fields, meta and folders
     *
     * @param array $input
     * @param int   $post_id The doc being updated, if any
     * @return array|\WP_Error
     */
    private function prepare_write( array $input, int $post_id = 0 ) {
        $prepared = [
            'post'    => [],
            'meta'    => [],
            'folders' => null,
        ];

        $post_fields = [
            'title'   => 'post_title',
            'content' => 'post_content',
            'excerpt' => 'post_excerpt',
            'status'  => 'post_status',
        ];
        foreach ( $post_fields as $key => $field ) {
            if ( isset( $input[ $key ] ) ) {
                $prepared[ 'post' ][ $field ] = $input[ $key ];
            }
        }

        // Agents can be steered by prompt injection, so filter their input even for users with unfiltered_html
        if ( isset( $prepared[ 'post' ][ 'post_title' ] ) ) {
            $prepared[ 'post' ][ 'post_title' ] = sanitize_text_field( $prepared[ 'post' ][ 'post_title' ] );
        }
        if ( isset( $prepared[ 'post' ][ 'post_content' ] ) ) {
            $prepared[ 'post' ][ 'post_content' ] = wp_kses_post( $prepared[ 'post' ][ 'post_content' ] );
        }
        if ( isset( $prepared[ 'post' ][ 'post_excerpt' ] ) ) {
            $prepared[ 'post' ][ 'post_excerpt' ] = sanitize_textarea_field( $prepared[ 'post' ][ 'post_excerpt' ] );
        }

        $status = $input[ 'status' ] ?? null;
        if ( null !== $status ) {
            if ( ! in_array( $status, self::STATUSES, true ) ) {
                return new \WP_Error( 'helpdocs_invalid_status', __( 'Invalid status.', 'admin-help-docs' ), [ 'status' => 400 ] );
            }
            if ( in_array( $status, [ 'publish', 'private' ], true ) && ! current_user_can( 'publish_posts' ) ) {
                return new \WP_Error( 'helpdocs_cannot_publish', __( 'You are not allowed to publish help docs.', 'admin-help-docs' ), [ 'status' => 403 ] );
            }
        }

        if ( isset( $input[ 'locations' ] ) ) {
            $locations = $this->prepare_locations( (array) $input[ 'locations' ], $post_id );
            if ( is_wp_error( $locations ) ) {
                return $locations;
            }
            $prepared[ 'meta' ][ 'helpdocs_locations' ] = $locations;
        }

        if ( isset( $input[ 'view_roles' ] ) ) {
            $roles   = array_map( 'sanitize_key', (array) $input[ 'view_roles' ] );
            $unknown = array_diff( $roles, array_keys( wp_roles()->get_names() ) );
            if ( $unknown ) {
                return new \WP_Error(
                    'helpdocs_invalid_role',
                    /* translators: %s: comma-separated role slugs */
                    sprintf( __( 'Unknown roles: %s', 'admin-help-docs' ), implode( ', ', $unknown ) ),
                    [ 'status' => 400 ]
                );
            }
            $prepared[ 'meta' ][ 'helpdocs_view_roles' ] = array_values( $roles );
        }

        if ( isset( $input[ 'api' ] ) ) {
            if ( ! in_array( $input[ 'api' ], [ 'default', 'yes', 'no' ], true ) ) {
                return new \WP_Error( 'helpdocs_invalid_api', __( 'Invalid api value.', 'admin-help-docs' ), [ 'status' => 400 ] );
            }
            $prepared[ 'meta' ][ 'helpdocs_api' ] = $input[ 'api' ];
        }

        if ( isset( $input[ 'folders' ] ) ) {
            $taxonomy = get_taxonomy( Folders::$taxonomy );
            if ( ! $taxonomy || ! current_user_can( $taxonomy->cap->assign_terms ) ) {
                return new \WP_Error( 'helpdocs_cannot_assign_folders', __( 'You are not allowed to add docs to folders.', 'admin-help-docs' ), [ 'status' => 403 ] );
            }
            $prepared[ 'folders' ] = array_values( array_filter( array_map( 'sanitize_text_field', (array) $input[ 'folders' ] ) ) );

            $new_folders = array_filter( $prepared[ 'folders' ], fn( $folder ) => ! term_exists( wp_slash( $folder ), Folders::$taxonomy ) );
            if ( $new_folders && ! current_user_can( $taxonomy->cap->manage_terms ) ) {
                return new \WP_Error( 'helpdocs_cannot_create_folders', __( 'You are not allowed to create folders.', 'admin-help-docs' ), [ 'status' => 403 ] );
            }
        }

        return $prepared;
    } // End prepare_write()


    /**
     * Turn locations given with plain site location keys into saved locations
     *
     * @param array $locations
     * @param int   $post_id The doc being updated, if any
     * @return array|\WP_Error
     */
    private function prepare_locations( array $locations, int $post_id = 0 ) {
        $site_locations = $this->site_locations_for( $post_id );
        $raw            = [];

        foreach ( $locations as $location ) {
            $location = (array) $location;
            $key      = (string) ( $location[ 'site_location' ] ?? '' );
            unset( $location[ 'site_location_label' ] );

            // Cast booleans and numbers here: input given as query string values may still be strings
            foreach ( [ 'toc', 'addt_params' ] as $field ) {
                if ( isset( $location[ $field ] ) ) {
                    $location[ $field ] = rest_sanitize_boolean( $location[ $field ] );
                }
            }
            if ( isset( $location[ 'order' ] ) ) {
                $location[ 'order' ] = intval( $location[ 'order' ] );
            }

            if ( ! isset( $site_locations[ $key ] ) ) {
                return new \WP_Error(
                    'helpdocs_unknown_location',
                    sprintf(
                        /* translators: 1: site location key, 2: example JSON */
                        __( 'Unknown site location "%1$s". Use a key from admin-help-docs/list-locations, or for any other admin page use the "custom" site location with its full URL, for example %2$s.', 'admin-help-docs' ),
                        $key,
                        wp_json_encode( [ 'site_location' => 'custom', 'custom' => admin_url( $key ) ], JSON_UNESCAPED_SLASHES )
                    ),
                    [ 'status' => 400 ]
                );
            }

            $fields = $site_locations[ $key ][ 'fields' ] ?? [];
            if ( in_array( 'page_location', $fields, true ) && empty( $location[ 'page_location' ] ) ) {
                return new \WP_Error(
                    'helpdocs_missing_page_location',
                    sprintf(
                        /* translators: 1: site location key, 2: comma-separated page locations */
                        __( 'Site location "%1$s" needs a page_location: one of %2$s.', 'admin-help-docs' ),
                        $key,
                        implode( ', ', array_keys( HelpDocs::page_locations() ) )
                    ),
                    [ 'status' => 400 ]
                );
            }

            if ( 'custom' === $key && empty( $location[ 'custom' ] ) ) {
                return new \WP_Error( 'helpdocs_missing_url', __( 'The "custom" site location needs the full admin page URL in "custom".', 'admin-help-docs' ), [ 'status' => 400 ] );
            }

            if ( 'element' === ( $location[ 'page_location' ] ?? '' ) && empty( $location[ 'css_selector' ] ) ) {
                return new \WP_Error( 'helpdocs_missing_selector', __( 'The "element" page location needs a css_selector.', 'admin-help-docs' ), [ 'status' => 400 ] );
            }

            $location[ 'site_location' ] = base64_encode( $key );
            $raw[] = $location;
        }

        return HelpDocs::sanitize_locations( $raw, $site_locations );
    } // End prepare_locations()


    /**
     * Site locations that can be saved on a doc
     *
     * Outside wp-admin the admin menu isn't built, so admin menu locations are often missing from
     * HelpDocs::site_locations(). Locations already saved on the doc are kept valid so it can be updated.
     *
     * @param int $post_id
     * @return array
     */
    private function site_locations_for( int $post_id ) : array {
        $site_locations = HelpDocs::site_locations();
        if ( ! $post_id ) {
            return $site_locations;
        }

        foreach ( HelpDocs::get_locations( $post_id ) as $location ) {
            $key = base64_decode( $location[ 'site_location' ] ?? '' );
            if ( '' !== $key && ! isset( $site_locations[ $key ] ) ) {
                $site_locations[ $key ] = [
                    'label'  => $key,
                    // The fields HelpDocs::site_locations() gives admin menu locations
                    'fields' => [ 'page_location', 'page_location:element:css_selector' ],
                ];
            }
        }

        return $site_locations;
    } // End site_locations_for()


    /**
     * Save a doc's meta and folders, then flush the caches
     *
     * @param int   $post_id
     * @param array $prepared From prepare_write()
     * @return void
     */
    private function save_doc( $post_id, array $prepared ) : void {
        foreach ( $prepared[ 'meta' ] as $key => $value ) {
            update_post_meta( $post_id, $key, wp_slash( $value ) );
        }

        if ( isset( $prepared[ 'meta' ][ 'helpdocs_locations' ] ) ) {
            HelpDocs::delete_legacy_location_meta( $post_id );
        }

        if ( null !== $prepared[ 'folders' ] ) {
            wp_set_object_terms( $post_id, wp_slash( $prepared[ 'folders' ] ), Folders::$taxonomy );
        }

        Helpers::flush_location_cache();
    } // End save_doc()


    /**
     * Format a doc for ability output
     *
     * @param \WP_Post $doc
     * @param bool     $full Whether to include content and access settings
     * @return array
     */
    private function prepare_doc( \WP_Post $doc, bool $full ) : array {
        $site_locations = HelpDocs::site_locations();
        $locations      = [];

        foreach ( HelpDocs::get_locations( $doc->ID ) as $location ) {
            if ( empty( $location[ 'site_location' ] ) ) {
                continue;
            }
            $key = base64_decode( $location[ 'site_location' ] );

            $location[ 'site_location' ] = $key;

            // Leave out empty fields (legacy docs have every field), so the location can be sent back as input
            $location = array_filter( $location, fn( $value ) => '' !== $value && [] !== $value && null !== $value );

            if ( isset( $site_locations[ $key ][ 'label' ] ) ) {
                $location[ 'site_location_label' ] = wp_strip_all_tags( $site_locations[ $key ][ 'label' ] );
            }
            $locations[] = $location;
        }

        $folders = get_the_terms( $doc->ID, Folders::$taxonomy );

        // Drafts have no GMT modified date until they are published
        $modified_gmt = ( '0000-00-00 00:00:00' === $doc->post_modified_gmt ) ? get_gmt_from_date( $doc->post_modified ) : $doc->post_modified_gmt;

        $result = [
            'id'        => $doc->ID,
            'title'     => $doc->post_title,
            'excerpt'   => $doc->post_excerpt,
            'status'    => $doc->post_status,
            'modified'  => mysql_to_rfc3339( $modified_gmt ),
            'locations' => $locations,
            'folders'   => ( is_array( $folders ) ) ? array_values( wp_list_pluck( $folders, 'name' ) ) : [],
            'edit_url'  => get_edit_post_link( $doc->ID, 'raw' ),
        ];

        if ( $full ) {
            $result[ 'content' ] = $doc->post_content;
        }

        // Access settings are only shown to people who can change them
        if ( $full && $this->can_edit() ) {
            $result[ 'view_roles' ] = array_values( array_filter( (array) get_post_meta( $doc->ID, 'helpdocs_view_roles', true ) ) );
            $result[ 'api' ]        = get_post_meta( $doc->ID, 'helpdocs_api', true ) ?: 'default';
        }

        return $result;
    } // End prepare_doc()


    /**
     * Get a help doc post by ID
     *
     * @param mixed $id
     * @return \WP_Post|null
     */
    private function get_post( $id ) : ?\WP_Post {
        $doc = get_post( absint( $id ) );
        return ( $doc && HelpDocs::$post_type === $doc->post_type && 'trash' !== $doc->post_status ) ? $doc : null;
    } // End get_post()


    /**
     * Not found error
     *
     * @return \WP_Error
     */
    private function not_found() : \WP_Error {
        return new \WP_Error( 'helpdocs_not_found', __( 'Help doc not found.', 'admin-help-docs' ), [ 'status' => 404 ] );
    } // End not_found()

}


Abilities::instance();
