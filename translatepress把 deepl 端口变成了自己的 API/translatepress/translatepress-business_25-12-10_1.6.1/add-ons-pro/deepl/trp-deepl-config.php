<?php
if ( ! defined( 'ABSPATH' ) ) exit;

add_filter( 'trp_deepl_enable_queue_batching', '__return_true' );
add_filter( 'trp_deepl_queue_threshold', function() { return 10; });
add_filter( 'trp_deepl_queue_wait_ms', function() { return 100; });
add_filter( 'trp_deepl_queue_max_size', function() { return 50; });
add_filter( 'trp_deepl_use_parallel_requests', '__return_true' );
add_filter( 'trp_deepl_max_parallel_requests', function( $max ) { return 20; });
add_filter( 'trp_deepl_chunk_size', function( $size ) { return 80; });
add_filter( 'trp_deepl_request_timeout', function( $timeout ) { return 120; });
add_filter( 'trp_deepl_throttle_duration', function( $duration ) { return 10; });
