<?php
/**
 * 卸载清理：删除插件写入的所有选项与定时任务。
 *
 * @package huluxia2wp
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

// 删除主设置项
delete_option( 'hlx_options' );

// 删除 v1.0 遗留的独立 option 键
$legacy_keys = array(
	'hlx_categories',
	'hlx_per_run',
	'hlx_interval_hours',
	'hlx_keywords',
	'hlx_banned',
	'hlx_wp_category',
	'hlx_post_status',
	'hlx_with_detail',
	'hlx_img_strategy',
	'hlx_rw_mode',
	'hlx_rw_title',
	'hlx_rw_shuffle',
	'hlx_syn_custom',
	'hlx_ai_url',
	'hlx_ai_key',
	'hlx_ai_model',
	'hlx_ai_prompt',
	'hlx_last_log',
);
foreach ( $legacy_keys as $key ) {
	delete_option( $key );
}

// 删除临时缓存
delete_transient( 'hlx_categories_cache' );
delete_transient( 'hlx_running_lock' );

// 清除定时任务
$timestamp = wp_next_scheduled( 'hlx_cron_event' );
while ( $timestamp ) {
	wp_unschedule_event( $timestamp, 'hlx_cron_event' );
	$timestamp = wp_next_scheduled( 'hlx_cron_event' );
}
wp_clear_scheduled_hook( 'hlx_cron_event' );

// 清理采集产生的文章元数据（可选：保留文章，只删 meta）
if ( apply_filters( 'hlx_cleanup_post_meta_on_uninstall', false ) ) {
	$wpdb->delete( $wpdb->postmeta, array( 'meta_key' => '_hlx_post_id' ) );
	$wpdb->delete( $wpdb->postmeta, array( 'meta_key' => '_hlx_reply_count' ) );
	$wpdb->delete( $wpdb->postmeta, array( 'meta_key' => '_hlx_praise' ) );
	$wpdb->delete( $wpdb->postmeta, array( 'meta_key' => '_hlx_author' ) );
	$wpdb->delete( $wpdb->postmeta, array( 'meta_key' => '_hlx_cover_url' ) );
}
