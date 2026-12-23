<?php
/**
 * REST Access Control
 *
 * The post type needs show_in_rest for the block editor, which would otherwise make published docs
 * readable by anyone at /wp-json/wp/v2/help-docs and through /wp-json/wp/v2/search.
 */

namespace PluginRx\AdminHelpDocs;

if ( ! defined( 'ABSPATH' ) ) exit;

class REST_Docs_Controller extends \WP_REST_Posts_Controller {

    /**
     * Require a logged in user to list docs
     *
     * @param \WP_REST_Request $request
     * @return true|\WP_Error
     */
    public function get_items_permissions_check( $request ) {
        if ( ! is_user_logged_in() ) {
            return new \WP_Error( 'rest_forbidden', __( 'You are not allowed to view help docs.', 'admin-help-docs' ), [ 'status' => rest_authorization_required_code() ] );
        }

        return parent::get_items_permissions_check( $request );
    } // End get_items_permissions_check()


    /**
     * Only allow users who can edit a doc, or who are allowed to view it, to read it
     *
     * @param \WP_Post $post
     * @return bool
     */
    public function check_read_permission( $post ) {
        if ( ! is_user_logged_in() || ! parent::check_read_permission( $post ) ) {
            return false;
        }

        if ( current_user_can( 'edit_post', $post->ID ) ) {
            return true;
        }

        return 'publish' === $post->post_status && empty( $post->post_password ) && Helpers::user_can_view( $post->ID );
    } // End check_read_permission()


    /**
     * Keep docs out of the REST search results for users who cannot manage them
     *
     * @param array $query_args
     * @return array
     */
    public static function filter_search_query( $query_args ) {
        if ( current_user_can( 'edit_posts' ) && Helpers::user_can_edit() ) {
            return $query_args;
        }

        $post_types = array_diff( (array) ( $query_args[ 'post_type' ] ?? [] ), [ HelpDocs::$post_type ] );
        if ( empty( $post_types ) ) {
            $query_args[ 'post__in' ] = [ 0 ];
        }
        $query_args[ 'post_type' ] = array_values( $post_types );

        return $query_args;
    } // End filter_search_query()

}


add_filter( 'rest_post_search_query', [ REST_Docs_Controller::class, 'filter_search_query' ] );
