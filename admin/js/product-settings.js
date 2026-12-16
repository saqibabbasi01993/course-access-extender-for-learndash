/**
 * Course Access Extender for LearnDash: Product Settings JS
 *
 * Shows the Course Extension fields (course select + access days input)
 * on the WooCommerce product edit screen only when the
 * "Course Extension Product" checkbox is ticked.
 *
 * Loaded only on product edit screens via wp_enqueue_script().
 *
 * @package SKFreelancers\LearnDashCourseExtension
 */

/* global jQuery */
( function ( $ ) {
	'use strict';

	function caelToggleCourseExtensionFields() {
		var isChecked = $( '#_cael_is_course_extension' ).is( ':checked' );
		$( '._cael_linked_course_id_field, ._cael_access_days_field' ).toggle( isChecked );
	}

	$( function () {
		caelToggleCourseExtensionFields();
		$( document ).on( 'change', '#_cael_is_course_extension', caelToggleCourseExtensionFields );
	} );

}( jQuery ) );
