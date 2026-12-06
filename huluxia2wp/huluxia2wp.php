<?php
/**
 * Plugin Name:       葫芦侠采集发布
 * Plugin URI:        https://example.com/huluxia2wp
 * Description:       自动采集葫芦侠三楼论坛帖子并发布为 WordPress 文章。支持多板块、关键词过滤、定时任务、去重、伪原创、图片跟随站点存储（本地/OSS/COS 等）。
 * Version:           1.26.2
 * Requires at least: 6.0
 * Requires PHP:      8.0
 * Author:            YG
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       huluxia2wp
 * Domain Path:       /languages
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'HLX_VERSION', '1.26.2' );
define( 'HLX_FILE', __FILE__ );
define( 'HLX_PATH', plugin_dir_path( __FILE__ ) );
define( 'HLX_URL', plugin_dir_url( __FILE__ ) );
define( 'HLX_API', 'http://floor.huluxia.com' );
define( 'HLX_QS', 'platform=2&gkey=000000&app_version=4.1.8&versioncode=367&market_id=floor_huluxia' );
define( 'HLX_OPTION', 'hlx_options' );
define( 'HLX_CRON_HOOK', 'hlx_cron_event' );
define( 'HLX_TASK_OPTION', 'hlx_task_state' );
// 更新兜底源（写死）：GitHub 不可达时按顺序尝试
define( 'HLX_UPDATE_FALLBACK_MANIFEST', 'https://cdn.jsdelivr.net/gh/maizll/huluxia2wp@main/hlx-update.json' );
define( 'HLX_UPDATE_FALLBACK_ZIP', 'https://cdn.jsdelivr.net/gh/maizll/huluxia2wp@main/huluxia2wp.zip' );
define( 'HLX_TASK_HOOK', 'hlx_task_cron' );

/* ==================================================================
 * 1. 工具函数
 * ================================================================== */

/**
 * 大小写不敏感包含判断
 * 用 str_contains + strtolower（纯 PHP 8 原生，不依赖 mbstring 扩展）
 */
function hlx_contains( string $haystack, string $needle ): bool {
	if ( '' === $needle ) {
		return true;
	}
	return str_contains( strtolower( $haystack ), strtolower( $needle ) );
}

/**
 * 读取插件设置（兼容 v1.0 的独立 option 键）
 */
function hlx_opt( string $key, mixed $default = '' ): mixed {
	if ( ! isset( $GLOBALS['hlx_options_cache'] ) ) {
		$cache = get_option( HLX_OPTION, array() );
		$GLOBALS['hlx_options_cache'] = is_array( $cache ) ? $cache : array();
	}
	$cache = $GLOBALS['hlx_options_cache'];

	if ( isset( $cache[ $key ] ) && '' !== $cache[ $key ] ) {
		return $cache[ $key ];
	}
	return $default;
}

/**
 * 写入设置（同时失效 hlx_opt 的缓存）
 */
function hlx_opt_set( string $key, mixed $value ): void {
	$all = get_option( HLX_OPTION, array() );
	if ( ! is_array( $all ) ) {
		$all = array();
	}
	$all[ $key ] = $value;
	update_option( HLX_OPTION, $all );
	hlx_opt_flush_cache();
}

/**
 * 失效缓存（写入 option 后调用）
 */
function hlx_opt_flush_cache(): void {
	unset( $GLOBALS['hlx_options_cache'] );
}

/**
 * 记录运行日志（同时写 WP 的错误日志，便于排查）
 */
function hlx_log( string $message, string $level = 'info' ): void {
	$logs = get_option( 'hlx_last_log', array() );
	if ( ! is_array( $logs ) ) {
		$logs = array();
	}
	$logs[] = array(
		'time' => current_time( 'mysql' ),
		'msg'  => $message,
	);
	if ( count( $logs ) > 200 ) {
		$logs = array_slice( $logs, -200 );
	}
	update_option( 'hlx_last_log', $logs, false );
	if ( 'error' === $level && defined( 'WP_DEBUG' ) && WP_DEBUG ) {
		error_log( '[hlx2wp] ' . $message );
	}
}

/* ==================================================================
 * 2. 采集 API
 * ================================================================== */

/**
 * 请求葫芦侠接口
 *
 * @param string $path   接口路径。
 * @param array  $params 查询参数。
 * @return array|null
 */
function hlx_api_get( string $path, array $params = array() ): ?array {
	$url = HLX_API . $path . '?' . HLX_QS;
	if ( $params ) {
		$url .= '&' . http_build_query( $params );
	}

	$response = wp_remote_get(
		$url,
		array(
			'timeout' => 20,
			'headers' => array(
				'User-Agent' => 'okhttp/3.8.1',
			),
		)
	);

	if ( is_wp_error( $response ) ) {
		hlx_log( sprintf( '接口请求失败 %s: %s', $path, $response->get_error_message() ), 'error' );
		return null;
	}

	$body = json_decode( wp_remote_retrieve_body( $response ), true );
	if ( ! is_array( $body ) ) {
		return null;
	}
	if ( isset( $body['status'] ) && 1 !== (int) $body['status'] && '' !== $body['msg'] ) {
		return null;
	}
	return $body;
}

/**
 * 获取全部板块
 *
 * @return array id => title
 */
function hlx_categories(): array {
	$cached = get_transient( 'hlx_categories_cache' );
	if ( is_array( $cached ) && ! empty( $cached ) ) {
		return $cached;
	}

	$json = hlx_api_get( '/category/list/ANDROID/2.0' );
	$cats = array();
	if ( $json && ! empty( $json['categories'] ) ) {
		foreach ( $json['categories'] as $cat ) {
			if ( ! empty( $cat['categoryID'] ) && $cat['categoryID'] > 0 ) {
				$cats[ (int) $cat['categoryID'] ] = $cat['title'];
			}
		}
	}
	if ( $cats ) {
		set_transient( 'hlx_categories_cache', $cats, 12 * HOUR_IN_SECONDS );
	} else {
		// 接口失败：用上次成功缓存兜底，避免下拉框空白
		$last = get_option( 'hlx_categories_backup', array() );
		if ( is_array( $last ) && $last ) {
			return $last;
		}
	}
	if ( $cats ) {
		update_option( 'hlx_categories_backup', $cats, false );
	}
	return $cats;
}

/**
 * 板块帖子列表
 */
function hlx_post_list( int $cat_id, int $start = 0, int $count = 20 ): array {
	$json = hlx_api_get(
		'/post/list/ANDROID/4.1.8',
		array(
			'start'   => (int) $start,
			'count'   => (int) $count,
			'cat_id'  => (int) $cat_id,
			'tag_id'  => 0,
			'sort_by' => 0,
		)
	);
	return ( $json && ! empty( $json['posts'] ) ) ? $json['posts'] : array();
}

/**
 * 帖子详情
 */
function hlx_post_detail( int $post_id ): ?array {
	$json = hlx_api_get(
		'/post/detail/ANDROID/2.0',
		array(
			'post_id'   => (int) $post_id,
			'page_no'   => 1,
			'page_size' => 30,
		)
	);
	return ( $json && ! empty( $json['post'] ) ) ? $json['post'] : null;
}

/* ==================================================================
 * 3. 伪原创
 * ================================================================== */

/**
 * 同义词库（可后台扩充）
 */
function hlx_synonyms(): array {
	static $map = null;
	if ( null !== $map ) {
		return $map;
	}

	$map = array(
		'软件名称' => array( '应用名', '软件名', 'APP名称' ),
		'软件版本' => array( '版本号', '当前版本', '版本信息' ),
		'软件大小' => array( '体积', '文件大小', '安装包大小' ),
		'软件介绍' => array( '功能简介', '应用介绍', '亮点速览' ),
		'分享'     => array( '推荐', '安利', '放出' ),
		'原创'     => array( '自制', '亲测', '首发整理' ),
		'解锁'     => array( '免激活', '已破解', '高级功能直开' ),
		'会员'     => array( 'VIP', '尊享权益', '付费功能' ),
		'永久'     => array( '长期', '无限期', '一直有效' ),
		'最新版'   => array( '新版', '近期更新版', '当前最新' ),
		'免费'     => array( '0元', '无成本', '免费提供' ),
		'教程'     => array( '上手指南', '图文攻略', '操作方法' ),
		'支持'     => array( '兼容', '适配', '可用' ),
		'无需'     => array( '不必', '省去', '不用' ),
		'可以'     => array( '能够', '可做到', '支持' ),
		'非常'     => array( '相当', '十分', '格外' ),
		'好用'     => array( '实用', '顺手', '体验不错' ),
		'推荐'     => array( '安利', '分享', '强烈安利' ),
		'安装'     => array( '安装使用', '装到手机', '部署' ),
		'运行'     => array( '跑起来', '启动', '执行' ),
		'优化'     => array( '改良', '调整', '精简' ),
		'增强'     => array( '强化', '提升', '增强版' ),
		'去除'     => array( '移除', '清除', '干掉' ),
		'关闭'     => array( '禁用', '关掉', '停用' ),
		'开启'     => array( '启用', '打开', '启动' ),
		'默认'     => array( '预设', '初始', '出厂' ),
		'自定义'   => array( '自定义配置', '个性化', '自行设定' ),
		'简单'     => array( '简洁', '容易上手', '轻松' ),
		'复杂'     => array( '繁琐', '麻烦', '繁琐复杂' ),
		'快速'     => array( '迅速', '高效', '飞快' ),
		'稳定'     => array( '可靠', '平稳', '不崩' ),
		'流畅'     => array( '顺滑', '顺畅', '无卡顿' ),
		'清晰'     => array( '高清', '清楚', '分明' ),
		'完整'     => array( '齐全', '完备', '一应俱全' ),
		'丰富'     => array( '多样', '充足', '海量' ),
		'新增'     => array( '增加', '添加', '新加' ),
		'删除'     => array( '删掉', '去除', '移除' ),
		'修改'     => array( '改动', '调整', '变更' ),
		'增加'     => array( '添入', '加上', '补充' ),
		'减少'     => array( '降低', '缩减', '减小' ),
		'支持'     => array( '兼容', '适配', '可用' ),
		'不支持'   => array( '不兼容', '无法适配', '用不了' ),
		'无法'     => array( '不能', '没法', '不可' ),
		'可以'     => array( '能够', '可做到', '支持' ),
		'需要'     => array( '要', '得', '需' ),
		'建议'     => array( '推荐', '最好', '不妨' ),
		'注意'     => array( '留意', '当心', '小心' ),
		'请'       => array( '麻烦', '劳驾', '请' ),
		'首先'     => array( '第一步', '开头', '起初' ),
		'然后'     => array( '接着', '接下来', '随后' ),
		'最后'     => array( '最终', '末了', '结尾' ),
		'此外'     => array( '另外', '除此之外', '同时' ),
		'因此'     => array( '所以', '故此', '因而' ),
		'但是'     => array( '不过', '然而', '可是' ),
		'而且'     => array( '并且', '同时', '另外' ),
		'如果'     => array( '假如', '要是', '倘若' ),
		'虽然'     => array( '尽管', '即便', '固然' ),
		'重要'     => array( '关键', '核心', '要紧' ),
		'主要'     => array( ' chiefly', '重点', '首要' ),
		'特别'     => array( '尤其', '格外', '分外' ),
		'普通'     => array( '常规', '一般', '平常' ),
		'优秀'     => array( '出色', '优异', '过人' ),
		'强大'     => array( '强劲', '给力', '牛' ),
		'方便'     => array( '便利', '省事', '轻松' ),
		'免费'     => array( '0元', '无成本', '免费提供' ),
		'绿色'     => array( '无毒', '纯净', '安全' ),
		'纯净'     => array( '干净', '清爽', '无广告' ),
		'广告'     => array( '推送', '弹窗', '推广' ),
		'卡顿'     => array( '不流畅', '卡', '顿' ),
		'闪退'     => array( '崩溃', '退出', '闪退' ),
		'省电'     => array( '低功耗', '耗电少', '续航强' ),
		'隐私'     => array( '安全', '不泄露', '保密' ),
		'无需root' => array( '免root', '不用root', '无需Root' ),
		'好用'     => array( '顺手', '实用', '省心' ),
		'清理'     => array( '瘦身', '深度清理', '优化' ),
		'工具'     => array( '神器', '小助手', '利器' ),
	);

	$custom = trim( (string) hlx_opt( 'syn_custom', '' ) );
	if ( $custom ) {
		foreach ( explode( ',', $custom ) as $pair ) {
			$kv = explode( '=', $pair, 2 );
			if ( 2 === count( $kv ) ) {
				$from = trim( $kv[0] );
				$tos  = array_filter( array_map( 'trim', explode( '|', $kv[1] ) ) );
				if ( $from && $tos ) {
					$map[ $from ] = $tos;
				}
			}
		}
	}
	return $map;
}

/**
 * 标题伪原创
 */
function hlx_rewrite_title( string $title ): string {
	if ( '1' !== (string) hlx_opt( 'rw_title', '1' ) ) {
		return $title;
	}
	$core = trim( preg_replace( '/【[^】]*】/u', '', $title ) );
	foreach ( hlx_synonyms() as $from => $tos ) {
		if ( hlx_contains( $core, $from ) ) {
			$core = str_ireplace( $from, $tos[ array_rand( $tos ) ], $core );
		}
	}
	$tpl = array(
		'%s（亲测可用）',
		'【纯分享】%s',
		'%s | 附使用说明',
		'强烈安利：%s',
		'%s，手慢无',
		'实测：%s',
		'今日份好货：%s',
	);
	return sprintf( $tpl[ array_rand( $tpl ) ], '' !== $core ? $core : $title );
}

/**
 * 本地正文改写（供 local 模式与 AI 降级复用）
 */
function hlx_local_rewrite( string $html ): string {
	// 1) 句式变换（先做，避免后续换词破坏句式）
	if ( '1' === (string) hlx_opt( 'rw_sentence', '1' ) ) {
		$html = hlx_rewrite_sentences( $html );
	}

	// 2) 同义词替换
	foreach ( hlx_synonyms() as $from => $tos ) {
		$html = str_ireplace( $from, $tos[ array_rand( $tos ) ], $html );
	}

	// 3) 标点变换
	$html = hlx_rewrite_punctuation( $html );

	if ( '1' === (string) hlx_opt( 'rw_shuffle', '1' ) ) {
		if ( preg_match_all( '/<p[^>]*>.*?<\/p>/s', $html, $matches ) && count( $matches[0] ) > 4 ) {
			$paras = $matches[0];
			$head  = array_slice( $paras, 0, 1 );
			$mid   = array_slice( $paras, 1, -1 );
			$tail  = array_slice( $paras, -1 );
			shuffle( $mid );
			for ( $i = 0; $i + 1 < count( $mid ); $i++ ) {
				if ( 0 === mt_rand( 0, 2 ) ) {
					$tmp       = $mid[ $i ];
					$mid[ $i ] = $mid[ $i + 1 ];
					$mid[ $i + 1 ] = $tmp;
					$i++;
				}
			}
			$html = implode( '', array_merge( $head, $mid, $tail ) );
		}
	}

	// 首尾引导语：默认关闭（注入模板句是"AI 味"的主要来源，想要再开）
	if ( '1' === (string) hlx_opt( 'rw_intro_outro', '0' ) ) {
		$intros = array(
			'<p>自己用了段时间才发的，直接说重点。</p>',
			'<p>不多说，需要的直接看下面。</p>',
		);
		$outros = array(
			'<p>有问题评论区说。</p>',
			'<p>就这些，用了有问题再回来补充。</p>',
		);

		// 与原文已有内容重复的句子不再注入（比如正文已有下载区就别再说"文末有获取方式"）
		$plain = wp_strip_all_tags( $html );
		$intro = $intros[ array_rand( $intros ) ];
		if ( false !== strpos( $plain, '下载' ) || false !== strpos( $plain, '获取方式' ) ) {
			$intro = '<p>老规矩，直接上干货，需要的自取。</p>';
		}
		$outro = $outros[ array_rand( $outros ) ];
		if ( false !== strpos( $plain, '评论区' ) ) {
			$outro = '<p>资源收集不易，觉得有用的话点个赞再走~</p>';
		}

		$html = $intro . $html . $outro;
	}

	return $html;
}

/**
 * AI 伪原创（OpenAI 兼容接口）
 */
function hlx_ai_rewrite( string $html ): string {
	$api    = trim( (string) hlx_opt( 'ai_url', '' ) );
	$key    = trim( (string) hlx_opt( 'ai_key', '' ) );
	$model  = trim( (string) hlx_opt( 'ai_model', '' ) );
	$prompt = trim( (string) hlx_opt( 'ai_prompt', '' ) );

	if ( ! $prompt ) {
		$prompt = '你是一个中文编辑。请把下面的文章改写成一篇表达不同但信息等价的中文文章：调整句式、替换同义表达、调整段落顺序，但完整保留所有链接、版本号、数字、图片标签和HTML结构原样。直接输出改写后的HTML，不要任何解释。';
	}
	if ( ! $api || ! $key || ! $model ) {
		return hlx_local_rewrite( $html );
	}

	$response = wp_remote_post(
		$api,
		array(
			'timeout' => 60,
			'headers' => array(
				'Content-Type'  => 'application/json',
				'Authorization' => 'Bearer ' . $key,
			),
			'body'    => wp_json_encode(
				array(
					'model'       => $model,
					'messages'   => array(
						array(
							'role'    => 'system',
							'content' => $prompt,
						),
						array(
							'role'    => 'user',
							'content' => $html,
						),
					),
					'temperature' => 0.9,
				)
			),
		)
	);

	if ( is_wp_error( $response ) ) {
		hlx_log( 'AI 改写失败，已降级为本地改写：' . $response->get_error_message(), 'error' );
		return hlx_local_rewrite( $html );
	}

	$json = json_decode( wp_remote_retrieve_body( $response ), true );
	$out  = isset( $json['choices'][0]['message']['content'] ) ? trim( $json['choices'][0]['message']['content'] ) : '';
	if ( ! $out ) {
		hlx_log( 'AI 改写返回为空，已降级为本地改写', 'error' );
		return hlx_local_rewrite( $html );
	}

	// AI 可能擅自删掉链接、图片、版本号 —— 必须校验，不合格就降级
	$check = hlx_verify_rewrite( $html, $out );
	if ( ! $check['ok'] ) {
		hlx_log( 'AI 改写结果不合格（' . $check['reason'] . '），已降级为本地改写', 'error' );
		return hlx_local_rewrite( $html );
	}

	hlx_log( 'AI 改写完成，校验通过' );
	return $out;
}

/**
 * 字符长度（无 mbstring 时用正则计数，避免按字节算导致中文失真）。
 */
function hlx_strlen( string $s ): int {
	if ( function_exists( 'mb_strlen' ) ) {
		return (int) mb_strlen( $s );
	}
	$n = preg_match_all( '/./us', $s );
	return $n ? (int) $n : strlen( $s );
}

/**
 * 截取字符（无 mbstring 时按 UTF-8 字符截）。
 */
function hlx_substr( string $s, int $start, ?int $length = null ): string {
	if ( function_exists( 'mb_substr' ) ) {
		return mb_substr( $s, $start, $length );
	}
	preg_match_all( '/./us', $s, $m );
	$arr = $m[0];
	return implode( '', array_slice( $arr, $start, $length ) );
}

/**
 * 收集正文里的内容链接（排除图片 URL）。
 */
function hlx_collect_content_links( string $html ): array {
	$links = array();
	if ( preg_match_all( '#(?:href|src)=["\'](https?://[^"\']+)["\']#iu', $html, $m ) ) {
		foreach ( $m[1] as $u ) {
			// 图片 URL 不算内容链接
			if ( preg_match( '/\.(?:jpg|jpeg|png|gif|webp|bmp|avif)(?:\?|$)/i', $u ) ) {
				continue;
			}
			$links[] = $u;
		}
	}
	// 纯文本 URL（不在标签里的）
	if ( preg_match_all( '#(?<!["\'>])\bhttps?://[^\s"\'<>]+#iu', wp_strip_all_tags( $html ), $m2 ) ) {
		foreach ( $m2[0] as $u ) {
			if ( preg_match( '/\.(?:jpg|jpeg|png|gif|webp|bmp|avif)(?:\?|$)/i', $u ) ) {
				continue;
			}
			$links[] = $u;
		}
	}
	return array_values( array_unique( $links ) );
}

/**
 * 校验 AI 改写结果是否保持原内容的关键要素。
 *
 * 重点：下载链接、图片、版本号/数字不能丢或改。
 *
 * @param string $src 原文。
 * @param string $out 改写后。
 * @return array ok(bool) + reason(string)
 */
function hlx_verify_rewrite( string $src, string $out ): array {
	// 1) 下载类链接必须一个不少（图片 URL 单独用 <img> 数量检查，不重复算）
	$src_links = hlx_collect_content_links( $src );
	$out_links = hlx_collect_content_links( $out );
	foreach ( $src_links as $link ) {
		$bare = preg_replace( '#^https?://#', '', $link );
		$hit  = false;
		foreach ( $out_links as $ol ) {
			if ( $ol === $link || str_contains( $ol, $bare ) ) {
				$hit = true;
				break;
			}
		}
		if ( ! $hit ) {
			return array( 'ok' => false, 'reason' => '丢失链接 ' . hlx_substr( $link, 0, 50 ) );
		}
	}

	// 2) 图片数量不能少（img 标签 + 图片 URL 两个维度）
	$src_imgs = substr_count( $src, '<img' );
	$out_imgs = substr_count( $out, '<img' );
	if ( $out_imgs < $src_imgs ) {
		return array( 'ok' => false, 'reason' => '图片减少（' . $src_imgs . '→' . $out_imgs . '）' );
	}
	if ( count( $out_links ) < count( $src_links ) ) {
		return array( 'ok' => false, 'reason' => '链接减少（' . count( $src_links ) . '→' . count( $out_links ) . '）' );
	}

	// 3) 版本号/关键数字不能丢
	preg_match_all( '/\d+(?:\.\d+)+/', $src, $sn );
	$src_nums = array_unique( $sn[0] ?? array() );
	preg_match_all( '/\d+(?:\.\d+)+/', $out, $on );
	$out_nums = array_unique( $on[0] ?? array() );
	foreach ( $src_nums as $n ) {
		if ( ! in_array( $n, $out_nums, true ) ) {
			return array( 'ok' => false, 'reason' => '丢失版本号 ' . $n );
		}
	}

	// 4) 篇幅不能缩水太多（防止 AI 只返回摘要）
	$src_len = hlx_strlen( wp_strip_all_tags( $src ) );
	$out_len = hlx_strlen( wp_strip_all_tags( $out ) );
	if ( $src_len > 100 && $out_len < $src_len * 0.5 ) {
		return array( 'ok' => false, 'reason' => '内容缩水过多（' . $src_len . '→' . $out_len . ' 字）' );
	}

	return array( 'ok' => true, 'reason' => '' );
}

/**
 * 句式变换：把常见的中文陈述句改成不同表达。
 *
 * 比单纯换同义词更接近"伪原创"，同时不破坏数字、链接和 HTML 结构。
 *
 * @param string $html 正文。
 * @return string
 */
function hlx_rewrite_sentences( string $html ): string {
	// 每条规则：正则 + 组号映射（避免 $1 转义踩坑）
	$rules = array(

		// "可以去X" → "可以前往X"
		array( 'pattern' => '#([，。！？\s])可以去([一-龥]{2,8})#u', 'out' => array( 1, '可以前往', 2 ) ),
		// "如果你想X" → "想X的话"
		array( 'pattern' => '#(^|[，。！？\s])如果你想([一-龥]{2,12})#u', 'out' => array( 1, '想', 2, '的话' ) ),
		// "我建议X" → "建议X"
		array( 'pattern' => '#(^|[，。！？\s])我建议([一-龥]{2,12})#u', 'out' => array( 1, '建议', 2 ) ),
		// "在X的时候" → "X期间"
		array( 'pattern' => '#(^|[，。！？\s])在([一-龥]{2,8})的时候#u', 'out' => array( 1, 2, '期间' ) ),
		// "还有就是X" → "另外X"
		array( 'pattern' => '#(^|[，。！？\s])还有就是([一-龥]{2,12})#u', 'out' => array( 1, '另外', 2 ) ),
		// "通过X实现" → "借助X达成"
		array( 'pattern' => '#(^|[，。！？\s])通过([一-龥]{2,10})实现#u', 'out' => array( 1, '借助', 2, '达成' ) ),
		// "使用起来X" → "用起来X"
		array( 'pattern' => '#(^|[，。！？\s])使用起来([一-龥]{1,8})#u', 'out' => array( 1, '用起来', 2 ) ),
		// "需要注意的X" → "要留意的X"
		array( 'pattern' => '#([，。！？\s])需要注意的([一-龥]{1,8})#u', 'out' => array( 1, '要留意的', 2 ) ),
		// "总的来说" → "整体来看"
		array( 'pattern' => '#(^|[，。！？\s])总的来说#u', 'out' => array( 1, '整体来看' ) ),
		// "不仅仅是X" → "不只X"
		array( 'pattern' => '#(^|[，。！？\s])不仅仅是([一-龥]{2,10})#u', 'out' => array( 1, '不只', 2 ) ),
		// "非常感谢" → "多谢"
		array( 'pattern' => '#(^|[，。！？\s])非常感谢#u', 'out' => array( 1, '多谢' ) ),
	);

	// 只在标签之外的纯文本段做替换：
	// 1) 不会破坏 HTML 属性
	// 2) 段落首句也能匹配到（段首没有标点前缀）
	$html = preg_replace_callback(
		'#>[^<]+<#u',
		static function ( $seg ) use ( $rules ) {
			$text = substr( $seg[0], 1, -1 ); // 去掉首尾标签尖括号
			foreach ( $rules as $rule ) {
				$text = preg_replace_callback(
					$rule['pattern'],
					static function ( $m ) use ( $rule ) {
						$out = '';
						foreach ( $rule['out'] as $part ) {
							if ( is_int( $part ) ) {
								$out .= $m[ $part ] ?? '';
							} else {
								$out .= $part;
							}
						}
						return $out;
					},
					$text
				);
			}
			return '>' . $text . '<';
		},
		$html
	);

	return $html;
}

/**
 * 标点变换：把部分标点换成等价表达，增加文本差异度。
 */
function hlx_rewrite_punctuation( string $html ): string {
	if ( '1' !== (string) hlx_opt( 'rw_punctuation', '1' ) ) {
		return $html;
	}

	// 把部分逗号换成顿号/分号，增加文本差异度
	$html = preg_replace_callback(
		'/[，,]/u',
		static function ( $m ) {
			return ( mt_rand( 0, 9 ) < 3 ) ? '；' : $m[0];
		},
		$html
	);

	return $html;
}

/**
 * 正文伪原创入口
 */
function hlx_rewrite_content( string $html ): string {
	$mode = (string) hlx_opt( 'rw_mode', 'local' );
	if ( 'off' === $mode ) {
		return $html;
	}
	if ( 'ai' === $mode ) {
		return hlx_ai_rewrite( $html );
	}
	return hlx_local_rewrite( $html );
}

/* ==================================================================
 * 3.5 内容过滤（版权 / 广告 / 无下载链接）
 * ================================================================== */

/**
 * 默认的版权类正则（按行匹配，命中即删除该行）。
 */
function hlx_default_copyright_patterns(): array {
	return array(
		'/^【?版权声明】?.*$/u',
		'/^.{0,20}版权(归|所有|声明).{0,60}$/u',
		'/^.{0,20}转载(请|请注明|自).{0,60}$/u',
		'/^.{0,30}(首发|原文地址|本文来自|来源于|出处[:：]).{0,80}$/u',
		'/^.{0,10}(本资源|此资源|该资源)仅供(学习|交流|研究).{0,60}$/u',
		'/^.{0,20}请(支持|购买)正版.{0,60}$/u',
		'/^.{0,20}侵权(联系|删).{0,60}$/u',
		'/^.{0,40}(更多资源|资源下载|获取方式|获取地址).{0,60}$/u',
	);
}

/**
 * 默认的广告类正则（按行匹配）。
 */
function hlx_default_ad_patterns(): array {
	return array(
		'/^.*(加(微信|QQ|q群|群|好友)|扫码|关注(公众号|微信)|威信|VX|vx|weixin).{0,60}$/u',
		'/^.*(QQ|q q|q群|扣群|群号|频道)[:：\s]*[0-9]{5,12}$/u',
		'/^.*(代理|招商|加盟|变现|兼职|刷单|网赚).{0,60}$/u',
		'/^.*(白嫖|小坤子|不吱声|吱一声|扣1|懂的都懂|拿走不谢).{0,60}$/u',
		'/^.*(先转存|防止和谐|防和谐|资源和谐|失效补|和谐了).{0,80}$/u',
		'/^.*(楼主声明|本资源来自网络|来源于网络|收集于网络).{0,120}$/u',
		'/^.*(不可用于任何商业|一切后果|使用者自行|自行承担).{0,120}$/u',
		'/^.*(如本内容涉及|涉及损失|您的权益|通知楼主|最短时间内删除).{0,120}$/u',
		'/^.*(免责声明|如有侵权|联系删除|24小时内删除).{0,120}$/u',
		'/^[\s\p{P}\p{S}]+$/u',
		// ── 废话 / 模板话术 ──
		'/^.*(拿走|搬走|自取|吱一声|吱个声|不吱声|白嫖|白嫖怪|不做白嫖|点个赞|求赞|点赞|求关注|关注我).{0,40}$/u',
		'/^.*(先转存|防止和谐|防和谐|资源和谐|失效补|和谐了|转存后下载|保存后再下).{0,60}$/u',
		'/^.*(楼主声明|免责声明|版权声明|声明)[:：]?.*$/u',
		'/^.*(资源来自网络|网络收集|网友提供|来源于网络|信息来自网络|版权争议|与本社区无关).{0,80}$/u',
		'/^.*(涉及商业|商业盈利|盈利目的|不得用于|仅限用于学习|仅供学习|学习目的).{0,80}$/u',
		'/^.*(请支持购买正版|支持正版|购买正版服务).{0,60}$/u',
		'/^.*(如有侵权|如果侵犯|涉及损失|您的权益|通知我|通知楼主|立即删除|最短时间内删除|24小时内删除).{0,80}$/u',
		'/^.*(更多精彩内容|更多资源|点击下方|点击文字|即可直达|关注公众号|进群|加群).{0,80}$/u',
		'/^[—=\-_*~·.。\s]{5,}$/u',                       // 隔离线 / 分隔线
		'/^[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}\s]+$/u',  // 纯 emoji 行
		'/^.*(热帖专用|隔离线|分隔线|以下正文|正文开始|正文结束|THE END).{0,30}$/u',
		// 堆砌自己其他帖子的推广列表（#【分享】xxx# 形式）
		'/^#【[^】]{1,12}】.{0,80}#$/u',
		'/^\s*[🔻🔺👉⭐️✨📌]\s*[【\[]?\s*下载地址\s*[】\]]?\s*[🔻🔺👈⭐️✨📌]?.*$/u',
		'/^.*(别忘了关注楼主|记得关注|关注楼主|点关注|一键三连).{0,40}$/u',
		'/^.*(网盘|云盘)\s*[:：]\s*$/u',
		// 单独的链接行（链接已提取进隐藏区，正文不该再有）
		'/^https?:\/\/[^\s]+$/iu',
		'/^(?:www\.)?[a-z0-9\-]+\.[a-z]{2,}\/[^\s]+$/iu',
		'/^.*(下载后.{0,10}(24|十二)小时|彻底删除|及时删除|请于.{0,10}内删除).{0,80}$/u',
		'/^.*(提取码|密码|访问码)\s*[:：]\s*[0-9a-zA-Z]{4,8}\s*$/u',
		'/^.{0,20}(网盘|夸克|阿里|百度)会员(优惠|低价|折扣).{0,60}$/u',
		'/^.{0,30}(充值|优惠|折扣|返利|佣金).{0,10}[0-9]+[%％].{0,30}$/u',
		'/^.{0,10}(广告|赞助|推广|置顶)[:：].{0,80}$/u',
	);
}

/**
 * 把后台设置的正则字符串（每行一条）展开为数组，并合并默认规则。
 *
 * @param string $option_key 自定义规则对应的 option 键。
 * @param array  $defaults   默认规则。
 * @return array
 */
function hlx_build_patterns( string $option_key, array $defaults ): array {
	$patterns = $defaults;
	$custom   = trim( (string) hlx_opt( $option_key, '' ) );
	if ( '' !== $custom ) {
		foreach ( preg_split( '/\r\n|\r|\n/', $custom ) as $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}
			// 支持 /regex/u 形式，否则按纯文本处理
			if ( preg_match( '#^/(.+)/[a-z]*$#u', $line, $m ) ) {
				$patterns[] = $m[1];
			} else {
				$patterns[] = '/^.*' . preg_quote( $line, '/' ) . '.*$/u';
			}
		}
	}
	return $patterns;
}

/**
 * 过滤正文：去版权行、去广告行、去推广链接。
 *
 * @param string $html 伪原创后的 HTML。
 * @return array [过滤后的 html, 命中的行数]
 */
function hlx_filter_content( string $html, string $keep_url = '' ): array {
	// 先归一化行边界，否则 <br /> 分隔的内容会被当成一行，逐行规则全部失效
	$html = hlx_normalize_lines( $html );

	$hit = 0;

	// 1) 版权行
	if ( '1' === (string) hlx_opt( 'filter_copyright', '1' ) ) {
		foreach ( hlx_build_patterns( 'filter_copyright_custom', hlx_default_copyright_patterns() ) as $pattern ) {
			$html_before = $html;
			$html        = preg_replace( $pattern . 'm', '', $html );
			if ( null !== $html && $html !== $html_before ) {
				$hit++;
			}
		}
	}

	// 2) 广告行
	if ( '1' === (string) hlx_opt( 'filter_ads', '1' ) ) {
		foreach ( hlx_build_patterns( 'filter_ads_custom', hlx_default_ad_patterns() ) as $pattern ) {
			$html_before = $html;
			$html        = preg_replace( $pattern . 'm', '', $html );
			if ( null !== $html && $html !== $html_before ) {
				$hit++;
			}
		}
	}

	// 3) 推广链接（留正文文本，去 <a> 标签）——若正文中的网盘链接已被提取为主下载地址，则保留
	if ( '1' === (string) hlx_opt( 'filter_links', '1' ) ) {
		$keep = $keep_url;
		$html = preg_replace_callback(
			'/<a\b[^>]*href\s*=\s*["\']([^"\']*)["\'][^>]*>(.*?)<\/a>/is',
			function ( $m ) use ( $keep, &$hit ) {
				$href = $m[1];
				if ( $keep && str_contains( $href, $keep ) ) {
					return $m[0]; // 主下载链接，保留
				}
				if ( preg_match( '/pan\.baidu|lanzou|aliyundrive|夸克|123pan|ctfile|weifeng|quark\.cn|alipan/i', $href ) ) {
					$hit++;
					return '';
				}
				return $m[0];
			},
			$html
		);
	}

	// 清理过滤后留下的空段落
	$html = preg_replace( '/<p[^>]*>(\s|&nbsp;|<br\s*\/?>)*<\/p>/i', '', $html );

	return array( $html, $hit );
}

/**
 * 返回帖子应被跳过的原因（null = 不跳过）。
 *
 * @param array $post 帖子数据（需已含 appUrl / detail）。
 * @return string|null
 */
function hlx_skip_reason( array $post ): ?string {
	// 图片资源帖：无条件放行（不受热门/垃圾/下载链接规则影响）
	if ( hlx_is_image_post( $post ) ) {
		return null;
	}

	// 只采集热门帖
	if ( '1' === (string) hlx_opt( 'hot_only', '0' ) && ! hlx_is_hot_post( $post ) ) {
		return '不够热门';
	}

	// 垃圾帖（灌水/低价值求助）——热门帖在 hlx_is_junk_post 内部已豁免
	if ( hlx_is_junk_post( $post ) ) {
		return '垃圾帖（低热度）';
	}

	if ( '1' === (string) hlx_opt( 'skip_no_download', '1' ) && empty( $post['appUrl'] ) ) {
		return '无下载链接';
	}
	if ( '1' === (string) hlx_opt( 'skip_no_images', '0' ) && empty( $post['images'] ) ) {
		return '无图片';
	}
	$min_len = (int) hlx_opt( 'min_content_length', 0 );
	if ( $min_len > 0 ) {
		$content_text = wp_strip_all_tags( (string) ( $post['detail'] ?? '' ) );
		$len          = function_exists( 'mb_strlen' ) ? mb_strlen( $content_text ) : strlen( $content_text );
		if ( $len < $min_len ) {
			return sprintf( '正文 %d 字（少于 %d）', $len, $min_len );
		}
	}
	return null;
}

/**
 * 取帖子的热度指标（列表接口就有，省详情请求）。
 *
 * @param array $post 帖子数据。
 * @return array praise/comment/hit
 */
function hlx_post_heat( array $post ): array {
	return array(
		'praise'  => (int) ( $post['praise'] ?? 0 ),
		'comment' => (int) ( $post['commentCount'] ?? 0 ),
		'hit'     => (int) ( $post['hit'] ?? 0 ),
	);
}

/**
 * 判断帖子是否达到「热门」标准。
 *
 * 三项任一达标即算热门（点赞 / 评论 / 浏览）。
 * 阈值基于葫芦侠实际分布：评论中位 4、p75=20；点赞 p75=3；浏览 p75=629。
 *
 * @param array $post 帖子数据。
 * @return bool
 */
function hlx_is_hot_post( array $post ): bool {
	if ( '1' !== (string) hlx_opt( 'hot_only', '0' ) ) {
		return false;
	}
	$h = hlx_post_heat( $post );
	return $h['praise'] >= (int) hlx_opt( 'hot_min_praise', 5 )
		|| $h['comment'] >= (int) hlx_opt( 'hot_min_comments', 10 )
		|| $h['hit'] >= (int) hlx_opt( 'hot_min_hit', 500 );
}

/**
 * 判断帖子是否为「垃圾帖」（低价值灌水/求助帖）。
 *
 * 按标题标签识别：求助、热聊、闲聊、讨论、水贴、签到、吐槽 等。
 * 如果帖子本身很热门则不算垃圾（好求助帖大家都在讨论，值得采集）。
 *
 * @param array $post 帖子数据。
 * @return bool
 */
function hlx_is_junk_post( array $post ): bool {
	if ( '1' !== (string) hlx_opt( 'skip_junk_posts', '0' ) ) {
		return false;
	}
	// 热门帖不判为垃圾
	$h = hlx_post_heat( $post );
	if ( $h['praise'] >= (int) hlx_opt( 'hot_min_praise', 5 )
		|| $h['comment'] >= (int) hlx_opt( 'hot_min_comments', 10 )
		|| $h['hit'] >= (int) hlx_opt( 'hot_min_hit', 500 ) ) {
		return false;
	}

	$title = (string) ( $post['title'] ?? '' );
	// 标题标签【xxx】或开头的分类词
	if ( preg_match( '/【(?:求助|求助帖|热聊|闲聊|讨论|水贴|签到|吐槽|反馈|招募|灌水|扯淡|闲聊贴|问个问题)】/u', $title ) ) {
		return true;
	}
	// 无标签但标题本身就是这些词
	if ( preg_match( '/^(?:求助|求资源|求解答|有没有人|谁知道|求助帖|讨论一下)/u', trim( $title ) ) ) {
		return true;
	}
	return false;
}

/**
 * 判断帖子是否为「图片资源帖」。
 *
 * 这类帖子整篇内容就是几张图（壁纸/图集/素材），没有下载链接，
 * 但它本身就是资源 —— 不应该被「无下载链接」规则误杀。
 *
 * 判定依据：
 * 1. 图片数量达到阈值（默认 3 张）
 * 2. 正文文字很少（默认 200 字以内）—— 说明主体是图不是文
 * 3. 没有应用下载链接
 *
 * @param array $post 帖子数据。
 * @return bool
 */
function hlx_is_image_post( array $post ): bool {
	if ( '1' !== (string) hlx_opt( 'keep_image_posts', '1' ) ) {
		return false;
	}

	$imgs = (array) ( $post['images'] ?? array() );
	if ( ! $imgs ) {
		return false;
	}

	// 有应用下载链接 → 是应用帖，不是图片帖
	if ( ! empty( $post['appUrl'] ) ) {
		return false;
	}

	// 视频帖：图片只是封面，不是图片资源
	$title_v = (string) ( $post['title'] ?? '' );
	if ( preg_match( '/视频|短片|直播回放/u', $title_v ) ) {
		return false;
	}

	// 求助/反馈类：截图只是说明图，无论热度高低都不是图片资源
	$title_check = (string) ( $post['title'] ?? '' );
	if ( preg_match( '/【(?:求助|反馈|悬赏|意见|问答)】|意见反馈|求助帖/u', $title_check ) ) {
		return false;
	}

	// 用户开启了垃圾过滤时，垃圾帖也不算图片帖
	if ( '1' === (string) hlx_opt( 'skip_junk_posts', '0' ) && hlx_is_junk_post( $post ) ) {
		return false;
	}

	// 正文里没有任何网盘链接 → 确认没有可下载资源
	$detail = (string) ( $post['detail'] ?? '' );
	if ( hlx_extract_download_links( $detail ) ) {
		return false;
	}

	$text     = trim( wp_strip_all_tags( $detail ) );
	$text_len = hlx_strlen( $text );
	if ( $text_len <= 0 ) {
		$text_len = 1;
	}

	// 判定一：图片密度足够高（每百字至少 1 张图）——最可靠的信号
	//   图片资源帖：图3/文36、图9/文426、图4/文282  → 密度 0.08 / 0.021 / 0.014
	//   资讯长文：图4/文2169、图9/文3495           → 密度 0.0018 / 0.0026
	$density = count( $imgs ) / $text_len;

	// 规则 A：高密度少图 —— 自拍/表情包（1-4 张图 + 很短的字）
	//   自拍 1/40=0.025、表情包 3/15=0.2；求助截图会先被垃圾过滤排除
	$density_a = max( 0.005, (float) hlx_opt( 'image_post_density', 0.02 ) );
	if ( $density >= $density_a && count( $imgs ) >= 1 && count( $imgs ) <= 6 ) {
		return true;
	}

	// 规则 B：图集 —— 图片多（3 张以上）且密度不低于长文的 2 倍
	//   美化图集 9/1263=0.0071；资讯长文 4/3309=0.0012（排除）
	if ( count( $imgs ) >= max( 1, (int) hlx_opt( 'image_post_min_images', 3 ) ) && $density >= 0.005 ) {
		return true;
	}

	// 判定二：标题明确是图片资源 + 正文不太长
	$max_text = max( 0, (int) hlx_opt( 'image_post_max_text', 800 ) );
	if ( $text_len > $max_text ) {
		return false;
	}
	$title = (string) ( $post['title'] ?? '' );
	if ( preg_match( '/壁纸|图包|图集|素材|表情包|头像|签名|套图|写真|美化|图片|图标|主题|模型|涂装/u', $title ) ) {
		return true;
	}

	return false;
}

/**
 * 判断帖子是否应被跳过。
 *
 * @param array $post 帖子数据。
 * @return bool true = 跳过
 */
function hlx_should_skip( array $post ): bool {
	return null !== hlx_skip_reason( $post );
}

/**
 * 把葫芦侠系链接升级为 HTTPS（图床与接口都支持，避免站点 HTTPS 下混合内容被浏览器拦截）。
 */
function hlx_https_url( string $url ): string {
	if ( str_contains( $url, 'huluxia.com' ) ) {
		return str_replace( 'http://', 'https://', $url );
	}
	return $url;
}

/**
 * 从正文中提取网盘/下载链接（作为 appUrl 缺失时的兜底）。
 *
 * @param string $html 正文 HTML。
 * @return string 链接或空
 */
function hlx_extract_download_url( string $html ): string {
	// 去标签取纯文本（链接经常是纯文本形式，没有 <a> 标签）
	$text = wp_strip_all_tags( $html );

	// 已知网盘/下载站域名（子比收录的常见网盘）
	$hosts = 'pan\.baidu\.com|lanzou[a-z0-9]*\.(?:com|us|org)|lanzn\.com|pan\.quark\.cn|quark\.cn'
		. '|alipan\.com|aliyundrive\.com|123(?:pan|684)\.com|cloud\.189\.cn|caiyun\.139\.com'
		. '|share\.weiyun\.com|ctfile\.com|feimaoyun\.com|feimav\.(?:com|net)|mega\.nz'
		. '|pan\.xunlei\.com|xlpan\.com|ypan\.cc|gongzhu\.(?:com|net)|kuake\.cn';

	$url_body = '[0-9a-zA-Z]{1,20}/[0-9a-zA-Z\-_/]{2,80}|s/[0-9a-zA-Z\-_/]{2,80}';

	// ── 级别 1：带协议的完整链接（含纯文本形式）──
	if ( preg_match( '#https?://(?:' . $hosts . ')/[^\s"\'<>【】（）\[\]，。；！？、]+#iu', $text, $m ) ) {
		return esc_url_raw( rtrim( $m[0], " \t\n\r。，；)）！？!?\"'“”" ) );
	}

	// ── 级别 2：无协议裸域名（lanzouy.com/abc、pan.baidu.com/s/1xxx）──
	if ( preg_match( '#(?:www\.)?(?:' . $hosts . ')/[^\s"\'<>【】（）\[\]，。；！？、]{3,120}#iu', $text, $m ) ) {
		$url = 'https://' . preg_replace( '/^www\./i', '', $m[0] );
		return esc_url_raw( rtrim( preg_replace( '/^www\./i', '', $url ), " \t\n\r。，；)）！？!?\"'“”" ) );
	}

	// ── 级别 3：短链域名（lanzouy.com/xxx 之外的 s/ 与 u/ 形式已含于上），
	//    尝试任意包含"下载/网盘/提取"关键字的行里的普通 URL ──
	if ( preg_match( '/^.*(?:下载|网盘|链接|获取|地址).*$/um', $text, $line ) ) {
		if ( preg_match( '#https?://[a-z0-9\-_.]+\.[a-z]{2,}/[^\s"\'<>【】（）\[\]，。；！？、]{3,120}#iu', $line[0], $m ) ) {
			return esc_url_raw( rtrim( $m[0], " \t\n\r。，；)）！？!?\"'“”" ) );
		}
		// 该行里的裸域名
		if ( preg_match( '#(?:[a-z0-9\-]+\.)+(?:com|cn|net|org|cc|us|xyz|top|vip|link)/[0-9a-zA-Z\-_/]{3,100}#iu', $line[0], $m ) ) {
			$candidate = 'https://' . ltrim( $m[0], 'www.' );
			// 排除明显不是网盘的（论坛站内路径等）
			if ( ! preg_match( '#huluxia#i', $candidate ) ) {
				return esc_url_raw( rtrim( $candidate, " \t\n\r。，；)）！？!?\"'“”" ) );
			}
		}
	}

	// ── 级别 4：<a> 标签 href（含"下载/网盘/提取"文字）──
	if ( preg_match( '/<a[^>]*href=[\'"]([^\'"]+)[\'"][^>]*>[^<]*(?:下载|网盘|提取|获取|地址)/iu', $html, $m2 ) ) {
		return esc_url_raw( $m2[1] );
	}

	return '';
}

/**
 * 提取正文里的**全部**下载链接（去重、保序）。
 *
 * 很多帖子同时给百度盘 + 夸克 + 蓝奏等多个链接，内容还可能不同，
 * 必须全部提取出来一起隐藏，否则正文里剩下的等于白藏。
 *
 * @param string $html     正文 HTML。
 * @param int    $max      最多返回条数。
 * @return array [ ['url'=>..., 'label'=>...], ... ]
 */
function hlx_extract_download_links( string $html, int $max = 8 ): array {
	$text = wp_strip_all_tags( $html );

	$hosts = 'pan\.baidu\.com|lanzou[a-z0-9]*\.(?:com|us|org)|lanzn\.com|pan\.quark\.cn|quark\.cn'
		. '|alipan\.com|aliyundrive\.com|123(?:pan|684)\.com|cloud\.189\.cn|caiyun\.139\.com'
		. '|share\.weiyun\.com|ctfile\.com|feimaoyun\.com|feimav\.(?:com|net)|mega\.nz'
		. '|pan\.xunlei\.com|xlpan\.com|ypan\.cc|gongzhu\.(?:com|net)|kuake\.cn'
		. '|115\.com|115cdn\.com|jianguoyun\.com|pan\.baidu\.com|lanzou\.com';

	$found = array(); // url => label

	// 级别 1：带协议
	if ( preg_match_all( '#https?://(?:' . $hosts . ')/[^\s"\'<>【】（）\[\]，。；！？、]+#iu', $text, $m ) ) {
		foreach ( $m[0] as $u ) {
			$u = esc_url_raw( rtrim( $u, " \t\n\r。，；)）！？!?\"'“”" ) );
			if ( '' !== $u && ! isset( $found[ $u ] ) ) {
				$found[ $u ] = '';
			}
		}
	}

	// 级别 2：无协议裸域名
	if ( preg_match_all( '#(?:www\.)?(?:' . $hosts . ')/[^\s"\'<>【】（）\[\]，。；！？、]{3,120}#iu', $text, $m2 ) ) {
		foreach ( $m2[0] as $u ) {
			$u = 'https://' . preg_replace( '/^www\./i', '', $u );
			$u = esc_url_raw( rtrim( $u, " \t\n\r。，；)）！？!?\"'“”" ) );
			if ( '' !== $u && ! isset( $found[ $u ] ) ) {
				$found[ $u ] = '';
			}
		}
	}

	// 级别 3：a 标签
	if ( preg_match_all( '/<a[^>]*href=[\'"]([^\'"]+)[\'"][^>]*>[^<]{0,30}(?:下载|网盘|提取|获取|地址)/iu', $html, $m3 ) ) {
		foreach ( $m3[1] as $u ) {
			$u = esc_url_raw( $u );
			if ( '' !== $u && ! isset( $found[ $u ] ) ) {
				$found[ $u ] = '';
			}
		}
	}

	if ( ! $found ) {
		return array();
	}

	// 逐个找"上下文标签"：链接所在行或上一行里的网盘名
	$lines  = preg_split( '/\r\n|\n|\r/', $text );
	$labels = array(
		'百度'   => '百度网盘',
		'夸克'   => '夸克网盘',
		'蓝奏'   => '蓝奏云',
		'lanzou' => '蓝奏云',
		'123'    => '123盘',
		'阿里'   => '阿里云盘',
		'aliyun' => '阿里云盘',
		'天翼'   => '天翼云盘',
		'189'    => '天翼云盘',
		'微云'   => '腾讯微云',
		'weiyun' => '腾讯微云',
		'城通'   => '城通网盘',
		'ctfile' => '城通网盘',
		'迅雷'   => '迅雷云盘',
		'xunlei' => '迅雷云盘',
		'115'    => '115网盘',
		'飞猫'   => '飞猫云',
		'feimao' => '飞猫云',
		'mega'   => 'MEGA',
		'坚果'   => '坚果云',
		'jianguo'=> '坚果云',
	);

	foreach ( array_keys( $found ) as $url ) {
		$bare = preg_replace( '#^https?://#', '', $url );
		$label = '';
		foreach ( $lines as $i => $line ) {
			if ( str_contains( $line, $bare ) || str_contains( $line, $url ) ) {
				// 先看本行，再看上一行
				$cand = $line;
				if ( $i > 0 && ! preg_match( '/【|下载地址/', (string) $line ) ) {
					$cand .= ' ' . $lines[ $i - 1 ];
				}
				foreach ( $labels as $needle => $name ) {
					if ( false !== stripos( $cand, (string) $needle ) ) {
						$label = $name;
						break;
					}
				}
				break;
			}
		}
		if ( '' === $label ) {
			// 用域名兜底命名
			$host  = (string) wp_parse_url( $url, PHP_URL_HOST );
			$label = preg_replace( '/^(www\.|pan\.|share\.)/i', '', $host );
		}
		$found[ $url ] = $label;
	}

	$out = array();
	foreach ( $found as $url => $label ) {
		$out[] = array( 'url' => $url, 'label' => $label );
		if ( count( $out ) >= $max ) {
			break;
		}
	}
	return $out;
}

/**
 * 删除正文里含下载链接的那一段（含"下载地址/网盘/提取码"等提示行）。
 *
 * 链接已提取进隐藏区，正文再留着等于没隐藏。
 *
 * @param string $html     正文 HTML。
 * @param string $keep_url 已提取的主下载链接。
 * @return array [过滤后 html, 删除段数]
 */
function hlx_remove_download_lines( string $html, $keep_url ): array {
	// 支持传入单个链接或链接数组
	$keep_list = array();
	foreach ( (array) $keep_url as $u ) {
		$u = trim( (string) $u );
		if ( '' === $u ) {
			continue;
		}
		$keep_list[] = $u;
		$keep_list[] = preg_replace( '#^https?://#', '', $u );
		$keep_list[] = preg_replace( '#^www\.#', '', $u );
	}
	$keep_list = array_values( array_unique( array_filter( $keep_list ) ) );

	if ( ! $keep_list ) {
		return array( $html, 0 );
	}

	$removed = 0;

	// 按 HTML 块逐段切分（保留分隔符）
	$parts = preg_split( '/(<\/p\s*>|<\/div\s*>|<\/li\s*>|<\/h[1-6]\s*>|<br\s*\/?>)/i', $html, -1, PREG_SPLIT_DELIM_CAPTURE );
	$out   = '';

	for ( $i = 0; $i < count( $parts ); $i++ ) {
		$chunk = $parts[ $i ];
		if ( $i + 1 < count( $parts ) && preg_match( '/^(<\/(?:p|div|li|h[1-6])\s*>|<br\s*\/?>)/i', $parts[ $i + 1 ] ) ) {
			$chunk .= $parts[ ++$i ];
		}
		$text = trim( wp_strip_all_tags( $chunk ) );
		if ( '' === $text ) {
			$out .= $chunk;
			continue;
		}

		// 命中：正文里出现了任一已提取的链接（带/不带协议）
		$has_link = false;
		foreach ( $keep_list as $k ) {
			if ( '' !== $k && str_contains( $chunk, $k ) ) {
				$has_link = true;
				break;
			}
		}

		// 命中：链接的提示行（"下载地址：xxx" / "提取码：abcd" / "链接：..."），短行才算
		// 网盘名标签行（"百度网盘："、"夸克网盘：" 等单独成行的情况）
		$is_hint = preg_match( '/^[【\[]?\s*(?:下载(?:地址|链接|方式)?|链接|网盘|提取码|密码|访问码|访问密码|蓝奏\S*|百度\S*|夸克\S*|123\S*|阿里\S*|天翼\S*|微云|城通\S*|迅雷\S*|115\S*|飞猫\S*|坚果\S*|地址|注意|温馨提示|楼主声明)\s*[】\]]?\s*[:：]?/u', $text ) === 1
			&& strlen( $text ) <= 300;

		if ( $has_link || $is_hint ) {
			$removed++;
			continue;
		}
		$out .= $chunk;
	}

	// 清理空壳标签
	$out = preg_replace( '/<(p|div|li|h[1-6])[^>]*>(?:\s|&nbsp;|<br\s*\/?>)*<\/\1>/i', '', $out );
	return array( $out, $removed );
}

/**
 * 从正文提取网盘提取码/密码。
 *
 * @return string 提取码或空
 */
function hlx_extract_code( string $html ): string {
	$text = wp_strip_all_tags( $html );
	// 提取码/密码/访问码：xxx（4-8 位字母数字）
	if ( preg_match( '/(?:提取码|密码|访问码|访问密[码钥])[:：\s\\*]*([0-9a-zA-Z]{4,8})\b/u', $text, $m ) ) {
		return $m[1];
	}
	return '';
}

/* ==================================================================
 * 4. Gutenberg 区块序列化
 * ================================================================== */

/**
 * 把 HTML 文本转换为 Gutenberg 区块 markup。
 *
 * 核心块（段落/标题/列表/图片…）使用 `<!-- wp:xxx -->…<!-- /wp:xxx -->` 注释包裹，
 * 这样文章在 Gutenberg 中会被解析成真正的区块（而非单一「经典内容」块），
 * 从而可以正常使用行内编辑、列表视图、块样式面板等编辑器能力。
 *
 * @param string $html    原始 HTML。
 * @param string $tag     区块类型（core/paragraph、core/heading…）。
 * @param array  $attrs   区块属性。
 * @param string $content 区块内部 HTML。
 */
function hlx_block( string $tag, array $attrs, string $content, string $class_name = '' ): string {
	if ( $class_name ) {
		$attrs['className'] = $class_name;
	}

	// 优先用 WP 核心函数：它会对 < > & -- 做转义，保证块注释结构不被破坏
	if ( function_exists( 'get_comment_delimited_block_content' ) ) {
		return get_comment_delimited_block_content( $tag, $attrs, $content );
	}

	// 兜底：与核心 serialize_block_attributes() 行为一致
	$attr_json = '';
	if ( $attrs ) {
		$attr_json = wp_json_encode( $attrs, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		$attr_json = strtr(
			$attr_json,
			array(
				'\\'   => '\u005c',
				'--'  => '\u002d\u002d',
				'<'   => '\u003c',
				'>'   => '\u003e',
				'&'   => '\u0026',
				'"'   => '\u0022',
			)
		);
	}

	if ( str_starts_with( $tag, 'core/' ) ) {
		$short = substr( $tag, 5 );
		$open  = '<!-- wp:' . $short . ( $attr_json ? ' ' . $attr_json : '' ) . ' -->';
		$close = '<!-- /wp:' . $short . ' -->';
	} else {
		$open  = '<!-- wp:' . $tag . ( $attr_json ? ' ' . $attr_json : '' ) . ' -->';
		$close = '<!-- /wp:' . $tag . ' -->';
	}

	return $open . "\n" . $content . "\n" . $close . "\n\n";
}

/**
 * 把一段纯文本转成段落区块。
 */
function hlx_block_paragraph( string $text ): string {
	if ( '' === trim( $text ) ) {
		return '';
	}
	$text = trim( $text );
	// 保留行内 HTML（链接、强调），只转义裸 & 和尖括号
	return hlx_block( 'core/paragraph', array(), '<p>' . $text . '</p>' );
}

/**
 * 把多行文本按空行切分成多个段落区块。
 */
function hlx_block_paragraphs( string $text ): string {
	$text = trim( $text );
	if ( '' === $text ) {
		return '';
	}
	$parts = preg_split( '/\n\s*\n/', $text );
	$out   = '';
	foreach ( $parts as $part ) {
		$part = trim( $part );
		if ( '' === $part ) {
			continue;
		}
		// 单个段落内部的换行转成 <br>
		$part = nl2br( $part );
		$out .= hlx_block_paragraph( $part );
	}
	return $out;
}

/**
 * 生成高亮代码块（core/code，带语言属性，Gutenberg 与前台均会高亮）。
 *
 * @param string $code     代码内容。
 * @param string $language 语言标识，如 php / js / bash / json。
 */
function hlx_block_code( string $code, string $language = '' ): string {
	$code = trim( $code );
	if ( '' === $code ) {
		return '';
	}

	// 语言别名归一
	$map = array(
		'js'         => 'javascript',
		'py'         => 'python',
		'sh'         => 'bash',
		'shell'      => 'bash',
		'yml'        => 'yaml',
		'html'       => 'html',
		'xml'        => 'xml',
		'json'       => 'json',
		'php'        => 'php',
		'java'       => 'java',
		'go'         => 'go',
		'rs'         => 'rust',
		'c++'        => 'cpp',
		'c#'         => 'csharp',
		'text'       => 'plain',
		'none'       => 'plain',
	);
	$language = strtolower( trim( $language ) );
	if ( isset( $map[ $language ] ) ) {
		$language = $map[ $language ];
	}
	// 只允许安全的语言标识
	if ( ! preg_match( '/^[a-z0-9_+#-]+$/', $language ) ) {
		$language = 'plain';
	}

	$attrs = $language && 'plain' !== $language ? array( 'language' => $language ) : array();

	$inner = '<pre class="wp-block-code' . ( $attrs ? ' has-' . $attrs['language'] . '-language' : '' ) . '"><code>' . esc_html( $code ) . '</code></pre>';

	return hlx_block( 'core/code', $attrs, $inner );
}

/**
 * 生成图片区块（core/image，便于 Gutenberg 直接编辑图片）。
 *
 * 对齐核心 image/save 的产物：
 *   <figure class="wp-block-image size-large">
 *     <img src="…" alt="" class="wp-image-123"/>
 *   </figure>
 * alt 与 wp-image-{id} class 缺失会被 Gutenberg 判定为「块无效」。
 *
 * @param string $url      图片地址。
 * @param string $alt      替代文本。
 * @param int    $id       附件 ID（0 表示未入库）。
 * @param string $size_slug 尺寸 slug（large / full / medium…）。
 */
function hlx_block_image( string $url, string $alt = '', int $id = 0, string $size_slug = 'large' ): string {
	$attrs = array( 'url' => $url );
	if ( $id ) {
		$attrs['id'] = $id;
	}
	$attrs['alt']            = $alt;
	$attrs['sizeSlug']       = $size_slug;
	$attrs['linkDestination'] = 'none';

	$img_class = $id ? ' class="wp-image-' . $id . '"' : '';
	$extra     = hlx_img_extra_attrs( hlx_is_remote_url( $url ) );
	$inner     = '<figure class="wp-block-image size-' . esc_attr( $size_slug ) . '">'
		. '<img src="' . esc_url( $url ) . '" alt="' . esc_attr( $alt ) . '"' . $img_class . $extra . '/>'
		. '</figure>';
	return hlx_block( 'core/image', $attrs, $inner );
}

/**
 * 生成远程外链 <img> 的附加属性。
 *
 * 葫芦侠图床有防盗链：请求带 Referer 一律 403，不带才 200。
 * 浏览器加载图片默认会带 Referer（同站也带），所以必须加
 * referrerpolicy="no-referrer"，否则前台全是裂图。
 *
 * @param bool $is_remote 是否远程外链。
 * @return string 属性串
 */
function hlx_img_extra_attrs( bool $is_remote ): string {
	$attrs = ' loading="lazy"';
	if ( $is_remote ) {
		$attrs .= ' referrerpolicy="no-referrer"';
	}
	return $attrs;
}

/**
 * 判断 URL 是否为远程外链（不是本站上传的附件）。
 */
function hlx_is_remote_url( string $url ): bool {
	if ( '' === $url ) {
		return false;
	}
	// 本地附件 URL 通常含 uploads 目录
	if ( false !== strpos( $url, '/wp-content/uploads/' ) ) {
		return false;
	}
	return (bool) preg_match( '#^https?://#i', $url );
}

/**
 * 给正文 HTML 里的远程图片补 referrerpolicy="no-referrer"。
 *
 * 葫芦侠图床防盗链：带 Referer 返回 403。浏览器默认会发 Referer，
 * 所以外链图片必须显式声明不发，否则前台全是裂图。
 *
 * @param string $html 正文 HTML。
 * @return string
 */
function hlx_add_img_referrer_policy( string $html ): string {
	if ( false === stripos( $html, '<img' ) ) {
		return $html;
	}

	return preg_replace_callback(
		'#<img\b[^>]*>#i',
		static function ( $m ) {
			$tag = $m[0];
			if ( false !== stripos( $tag, 'referrerpolicy' ) ) {
				return $tag;
			}
			// 取 src 判断是否远程
			if ( ! preg_match( '#src=[\'"]([^\'"]+)[\'"]#i', $tag, $sm ) ) {
				return $tag;
			}
			if ( ! hlx_is_remote_url( $sm[1] ) ) {
				return $tag;
			}
			// 自闭合标签处理
			if ( '/' === substr( rtrim( $tag ), -1 ) ) {
				return substr( rtrim( $tag ), 0, -1 ) . ' referrerpolicy="no-referrer" />';
			}
			return str_replace( '>', ' referrerpolicy="no-referrer">', $tag );
		},
		$html
	);
}

/**
 * 生成图库区块（core/gallery，内嵌多个 core/image）。
 *
 * Gutenberg 中是一个可整体管理的图库：可调列数、裁剪、逐张替换。
 *
 * @param array $images 每项 [url, alt, id]。
 */
function hlx_block_gallery( array $images ): string {
	if ( ! $images ) {
		return '';
	}

	$inner_blocks = '';
	foreach ( $images as $img ) {
		$url = $img['url'] ?? '';
		if ( ! $url ) {
			continue;
		}
		$alt   = $img['alt'] ?? '';
		$id    = (int) ( $img['id'] ?? 0 );
		$attrs = array(
			'url'             => $url,
			'alt'             => $alt,
			'sizeSlug'        => 'large',
			'linkDestination' => 'none',
		);
		if ( $id ) {
			$attrs['id'] = $id;
		}
		$img_class = $id ? ' class="wp-image-' . $id . '"' : '';
		$extra     = hlx_img_extra_attrs( hlx_is_remote_url( $url ) );

		$img_html = '<figure class="wp-block-image size-large">'
			. '<img src="' . esc_url( $url ) . '" alt="' . esc_attr( $alt ) . '"' . $img_class . $extra . '/>'
			. '</figure>';

		$attr_json = function_exists( 'serialize_block_attributes' )
			? serialize_block_attributes( $attrs )
			: wp_json_encode( $attrs, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );

		$inner_blocks .= '<!-- wp:image ' . $attr_json . " -->\n" . $img_html . "\n<!-- /wp:image -->\n";
	}

	if ( ! $inner_blocks ) {
		return '';
	}

	// 核心 gallery save() 产物：attrs 里的 columns 必须与 figure 的 columns-N class 一致，
	// 否则 Gutenberg 会判定「区块包含无效内容」
	$inner_html = '<figure class="wp-block-gallery has-nested-images columns-3 is-layout-flow wp-block-gallery-is-layout-flow">'
		. "\n" . $inner_blocks . '</figure>';

	return hlx_block(
		'core/gallery',
		array(
			'linkTo'        => 'none',
			'columns'       => 3,
		),
		$inner_html
	);
}

/**
 * 生成按钮区块（core/buttons 内嵌 core/button）。
 *
 * core/buttons 的 save() 会输出 <div class="wp-block-buttons">，
 * 子块的 wp: 注释必须写在这个 div 内部，block parser 才能把它识别为 innerBlock。
 */
function hlx_block_button( string $text, string $url, string $style = 'fill' ): string {
	$a = '<div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="' . esc_url( $url ) . '" style="background-color:#2b7a3d;color:#fff;border-radius:6px;padding:10px 20px;text-decoration:none;display:inline-block">' . esc_html( $text ) . '</a></div>';

	$inner_button = '<!-- wp:button -->' . "\n" . $a . "\n" . '<!-- /wp:button -->';

	// wrapper div 内包住子块注释
	$content = '<div class="wp-block-buttons">' . "\n" . $inner_button . "\n" . '</div>';

	return hlx_block( 'core/buttons', array(), $content );
}

/**
 * 生成多个下载按钮（每个链接一个，带网盘名）。
 *
 * @param array  $links [ ['url'=>..., 'label'=>...], ... ]
 * @param string $style 按钮样式。
 * @return string 区块 markup
 */
function hlx_block_buttons( array $links, string $style = 'fill' ): string {
	$items = array();
	foreach ( $links as $l ) {
		$url   = (string) ( $l['url'] ?? '' );
		$label = (string) ( $l['label'] ?? '' );
		if ( '' === $url ) {
			continue;
		}
		$text = '' !== $label ? '⬇ ' . $label : __( '⬇ 点此下载', 'huluxia2wp' );
		$items[] = '<div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="' . esc_url( $url ) . '" style="background-color:#2b7a3d;color:#fff;border-radius:6px;padding:10px 20px;text-decoration:none;display:inline-block;margin:0 8px 8px 0" target="_blank" rel="nofollow noopener">' . esc_html( $text ) . '</a></div>';
	}

	if ( ! $items ) {
		return '';
	}

	$inner = '';
	foreach ( $items as $it ) {
		$inner .= '<!-- wp:button -->' . "\n" . $it . "\n" . '<!-- /wp:button -->' . "\n";
	}
	$content = '<div class="wp-block-buttons">' . "\n" . $inner . '</div>';

	return hlx_block( 'core/buttons', array(), $content );
}

/**
 * 生成一个「自定义 HTML / 经典」区块，用于承载不能转成原生块的复杂 HTML。
 */
function hlx_block_html( string $html ): string {
	return hlx_block( 'core/html', array(), $html );
}

/**
 * 生成子比隐藏内容区块。
 *
 * 按主题源码（js/gutenberg-extend.js → zibllblock/hide-content 的 save()）序列化：
 *
 *   <!-- wp:zibllblock/hide-content {"type":"payshow"} -->
 *   <div data-type="payshow"><span>[hidecontent type="payshow"]</span>
 *   …内容…
 *   <span>[/hidecontent]</span></div>
 *   <!-- /wp:zibllblock/hide-content -->
 *
 * 注意：<span> 包装是必需的 —— 主题短代码回调里有 substr 容错，
 * 专门用来剥掉开标签后的 </span> 与闭标签前的 <span>。
 *
 * 只能用合法的 type：reply / payshow / logged / password / vip1 / vip2
 * （主题的 $type_text[$type] 没有 isset 保护，非法值会触发 undefined index）。
 *
 * @param string $type     reply|payshow|logged|password|vip1|vip2。
 * @param string $inner    被隐藏的内容（区块 markup）。
 * @param string $password 密码模式的密码值。
 * @param string $desc     密码模式的提示文字。
 */
function hlx_block_hidecontent( string $type, string $inner, string $password = '', string $desc = '' ): string {
	$valid = array( 'reply', 'payshow', 'logged', 'password', 'vip1', 'vip2' );
	if ( ! in_array( $type, $valid, true ) ) {
		$type = 'reply';
	}

	$attrs = array( 'type' => $type );
	$open  = '<div data-type="' . esc_attr( $type ) . '"><span>[hidecontent type="' . esc_attr( $type ) . '"';
	$close = '<span>[/hidecontent]</span></div>';

	if ( 'password' === $type ) {
		$attrs['password'] = $password;
		$attrs['img_id']   = '';
		$attrs['img_url']  = '';
		$attrs['desc']     = $desc;

		$open .= ' password="' . esc_attr( $password ) . '" img_id="" img_url="" desc="' . esc_attr( $desc ) . '"';
		$close = '<span data-password="' . esc_attr( $password ) . '" data-img-id="" data-img-url="" data-desc="' . esc_attr( $desc ) . '">[/hidecontent]</span></div>';
	}

	$open .= ']</span>' . "\n" . $inner . "\n" . $close;

	return hlx_block( 'zibllblock/hide-content', $attrs, $open );
}

/**
 * 生成子比高亮代码块（zibllblock/enlighter）。
 *
 * 子比使用 EnlighterJS 高亮，保存结构为：
 * <pre><code class="gl" data-enlighter-language="php">…</code></pre>
 *
 * @param string $code     代码内容。
 * @param string $language 语言标识。
 */
function hlx_block_enlighter( string $code, string $language = 'generic' ): string {
	$code = trim( $code );
	if ( '' === $code ) {
		return '';
	}

	$language = strtolower( trim( $language ) );
	if ( ! preg_match( '/^[a-z0-9_+#-]+$/', $language ) || 'plain' === $language ) {
		$language = 'generic';
	}

	// 属性名是 c_language（主题源码 gutenberg-extend.min.js 的 save() 原文）
	$attrs = array(
		'c_language'  => $language,
		'theme'       => '',
		'highlight'   => '',
		'linenumbers' => '',
		'lineoffset'  => '',
		'title'       => '',
		'group'       => '',
	);

	// 内层是纯静态 HTML（无 wp: 注释），前台由 EnlighterJS 初始化 pre code.gl
	$inner = '<pre><code class="gl"'
		. ' data-enlighter-language="' . esc_attr( $language ) . '"'
		. ' data-enlighter-theme=""'
		. ' data-enlighter-highlight=""'
		. ' data-enlighter-linenumbers=""'
		. ' data-enlighter-lineoffset=""'
		. ' data-enlighter-title=""'
		. ' data-enlighter-group=""'
		. '>' . esc_html( $code ) . '</code></pre>';

	return hlx_block( 'zibllblock/enlighter', $attrs, $inner );
}

/**
 * 判断一行是否为废话（不依赖固定关键词的启发式判断）。
 *
 * @param string $text 行文本（已去标签）。
 * @return bool
 */
function hlx_is_junk_line( string $text ): bool {
	$text = trim( $text );
	if ( '' === $text ) {
		return true;
	}

	// 字符数：优先 mb_strlen；无 mbstring 时用正则数 UTF-8 字符（strlen 数的是字节，中文会失真）
	$len = function_exists( 'mb_strlen' ) ? mb_strlen( $text ) : ( preg_match_all( '/./us', $text ) ?: strlen( $text ) );

	// 1) 太短且无实义（<4 字，且不含数字/英文单词）
	if ( $len < 4 && ! preg_match( '/[a-zA-Z0-9]/', $text ) ) {
		return true;
	}

	// 2) 表情/符号占比过高（>60%）
	$symbols = preg_match_all( '/[\p{P}\p{S}]/u', $text );
	if ( $len > 0 && ( $symbols / $len ) > 0.6 ) {
		return true;
	}

	// 3) 同一字符重复过多（如"！！！！！！"、"哈哈哈哈哈哈"）
	if ( preg_match( '/(.)\1{4,}/u', $text ) ) {
		return true;
	}

	// 4) 纯语气词/感叹（好的、谢谢、感谢分享、顶、支持…）
	// 纯客套话：允许"谢谢/感谢/支持"等词与"分享/楼主/发布"等组合
	if ( preg_match( '/^(?:好|好的|谢谢|谢了|感谢|多谢|辛苦|辛苦了|分享|支持|顶|赞|棒|厉害|牛逼|666|收藏|mark|马克|已阅|路过|看看|下载|试试)(?:分享|楼主|发布|老板|大神|大佬|了|支持|一次|一波|一个)?[\s!！。.~～\p{P}]*(?:谢谢|感谢|分享|楼主|发布|了|老板)?[\s!！。.~～\p{P}]*$/iu', $text ) ) {
		return true;
	}

	// 5) 无空格的长串重复短语（内容空洞的循环文案）
	if ( $len > 30 && preg_match( '/(.{6,20})\1{2,}/u', $text ) ) {
		return true;
	}

	// 6) 关键词规则（模板话术/推广列表/声明/裸链接）
	foreach ( hlx_build_patterns( 'filter_junk_custom', hlx_default_ad_patterns() ) as $pattern ) {
		if ( preg_match( $pattern, $text ) ) {
			return true;
		}
	}

	return false;
}

/**
 * 废话行过滤：丢掉模板话术、纯符号行、空洞短句。
 *
 * @param string $html 正文 HTML。
 * @return array [过滤后 html, 删除行数]
 */
function hlx_filter_junk( string $html ): array {
	if ( '1' !== (string) hlx_opt( 'filter_junk', '1' ) ) {
		return array( $html, 0 );
	}

	// 归一化行边界：<br /> 分隔的内容必须拆成独立行才能逐行判断
	$html  = hlx_normalize_lines( $html );
	$lines = preg_split( '/\r\n|\n|\r/', $html );
	if ( ! is_array( $lines ) ) {
		return array( $html, 0 );
	}

	// 关键词规则（模板话术、推广列表、声明等）
	$patterns = hlx_build_patterns( 'filter_junk_custom', hlx_default_ad_patterns() );

	$removed = 0;
	$out     = array();
	foreach ( $lines as $line ) {
		$text = trim( wp_strip_all_tags( $line ) );
		if ( '' === $text ) {
			$out[] = $line;
			continue;
		}

		// 1) 关键词命中
		$hit = false;
		foreach ( $patterns as $pattern ) {
			if ( preg_match( $pattern, $text ) ) {
				$hit = true;
				break;
			}
		}
		// 2) 启发式（纯符号/空洞短句/重复字符）
		if ( $hit || hlx_is_junk_line( $text ) ) {
			$removed++;
			continue;
		}
		$out[] = $line;
	}

	return array( implode( "\n", $out ), $removed );
}

/**
 * 构建资源信息块（高亮代码）。
 *
 * 只输出接口真实返回的字段；没有真实信息就整块不输出，
 * 避免把文章标题重复显示一遍（标题已在文章标题栏）。
 *
 * @param array  $post         帖子数据。
 * @param string $extract_code 提取码。
 * @return string 区块 markup（无内容时为空串）
 */
function hlx_build_app_info_block( array $post, string $extract_code = '' ): string {
	if ( '1' !== (string) hlx_opt( 'show_app_info', '1' ) ) {
		return '';
	}

	$lines = array();

	// 资源名：只用接口给的 appName，没有就不显示
	if ( ! empty( $post['appName'] ) && '' !== trim( (string) $post['appName'] ) ) {
		$lines[] = '# ' . trim( (string) $post['appName'] );
	}
	if ( ! empty( $post['appVersion'] ) ) {
		$lines[] = '版本  : ' . $post['appVersion'];
	}
	if ( ! empty( $post['appSize'] ) ) {
		$lines[] = '大小  : ' . $post['appSize'];
	}
	if ( ! empty( $post['appIntroduce'] ) ) {
		$intro = trim( wp_strip_all_tags( (string) $post['appIntroduce'] ) );
		$intro = preg_replace( '/\s+/u', ' ', $intro );
		if ( '' !== $intro ) {
			$len = function_exists( 'mb_strlen' ) ? mb_strlen( $intro ) : strlen( $intro );
			if ( $len > 60 ) {
				$intro = ( function_exists( 'mb_substr' ) ? mb_substr( $intro, 0, 60 ) : substr( $intro, 0, 60 ) ) . '…';
			}
			$lines[] = '简介  : ' . $intro;
		}
	}
	if ( '' !== $extract_code ) {
		$lines[] = '提取码: ' . $extract_code;
	}
	// 来源行默认关闭
	if ( '1' === (string) hlx_opt( 'show_source_line', '0' ) ) {
		$lines[] = '来源  : 葫芦侠三楼';
	}

	if ( ! $lines ) {
		return '';
	}

	return hlx_block_enlighter( implode( "\n", $lines ), (string) hlx_opt( 'code_language', 'bash' ) );
}

/**
 * 把 HTML 块边界统一转成真实换行，便于逐行处理。
 *
 * wpautop 会把连续换行变成 <br />，导致整段内容挤在一行，
 * 逐行规则（^...$ 锚定）全部失效 —— 必须先归一化。
 */
function hlx_normalize_lines( string $html ): string {
	$html = str_replace( array( "\r\n", "\r" ), "\n", $html );
	return preg_replace(
		'/(<br\s*\/?>|<\/p\s*>|<\/div\s*>|<\/li\s*>|<\/h[1-6]\s*>|<\/blockquote\s*>|<\/figure\s*>)/i',
		"$1\n",
		$html
	);
}

/**
 * 去掉正文里连续重复的相同行（广告话术常被重复多遍）。
 */
function hlx_dedup_lines( string $html ): string {
	$html  = hlx_normalize_lines( $html );
	$lines = preg_split( '/\r\n|\n|\r/', $html );
	if ( ! is_array( $lines ) || count( $lines ) < 2 ) {
		return $html;
	}
	$out  = array();
	$prev = null;
	foreach ( $lines as $line ) {
		$norm = trim( wp_strip_all_tags( $line ) );
		if ( '' !== $norm && $norm === $prev ) {
			continue;
		}
		$out[] = $line;
		if ( '' !== $norm ) {
			$prev = $norm;
		}
	}
	return implode( "\n", $out );
}

/**
 * 判断文章内容是否已是区块 markup（含 wp: 注释）。
 */
function hlx_is_block_content( string $content ): bool {
	return str_contains( $content, '<!-- wp:' );
}

/**
 * 把一段 HTML 正文转换为 Gutenberg 区块序列。
 *
 * 规则：
 *  - <p> 段落      → core/paragraph
 *  - <h1>-<h6>    → core/heading（level 属性）
 *  - <ul>/<ol>    → core/list
 *  - <img>        → core/image
 *  - <blockquote> → core/quote
 *  - <pre>/<code> → core/code
 *  - 其余复杂 HTML → core/html（自定义 HTML 区块，保留原样）
 *
 * 这样文章在 Gutenberg 中是逐块结构，站长可正常使用行内编辑、列表视图、
 * 块样式面板等编辑器能力，而不是挤在一整块「经典内容」里。
 *
 * @param string $html 原始 HTML。
 */
function hlx_html_to_blocks( string $html ): string {
	$html = trim( $html );
	if ( '' === $html ) {
		return '';
	}

	// 远程图片补 referrerpolicy（防盗链绕过）
	$html = hlx_add_img_referrer_policy( $html );

	// 已经是区块 markup 就原样返回
	if ( hlx_is_block_content( $html ) ) {
		return $html;
	}

	$blocks = '';

	// 逐个顶层标签切分
	$pattern = '/<(p|h[1-6]|ul|ol|blockquote|pre|img|figure|div|table|hr|br)\b[^>]*>.*?<\/\1>|<(img|hr|br)\b[^>]*\/?>/is';

	if ( ! preg_match_all( $pattern, $html, $matches, PREG_OFFSET_CAPTURE ) ) {
		// 没有可识别的标签，整段作为自定义 HTML
		return hlx_block_html( $html );
	}

	$cursor = 0;
	foreach ( $matches[0] as $match ) {
		$tag   = $match[0];
		$start = $match[1];
		$len   = strlen( $tag );

		// 标签之间的纯文本，作为段落处理
		$between = substr( $html, $cursor, $start - $cursor );
		$between = trim( wp_strip_all_tags( $between ) );
		if ( '' !== $between ) {
			$blocks .= hlx_block_paragraph( $between );
		}

		$blocks .= hlx_html_tag_to_block( $tag );
		$cursor = $start + $len;
	}

	// 尾部剩余文本
	$tail = trim( wp_strip_all_tags( substr( $html, $cursor ) ) );
	if ( '' !== $tail ) {
		$blocks .= hlx_block_paragraph( $tail );
	}

	return $blocks;
}

/**
 * 单个 HTML 标签转成对应区块。
 */
function hlx_html_tag_to_block( string $tag ): string {
	$lower = strtolower( $tag );

	// 自闭合标签
	if ( preg_match( '/^<img\b([^>]*)>/i', $tag, $m ) ) {
		$attrs = array();
		if ( preg_match( '/src=["\']([^"\']+)["\']/i', $m[1], $s ) ) {
			$attrs['url'] = $s[1];
		}
		if ( preg_match( '/alt=["\']([^"\']*)["\']/i', $m[1], $a ) ) {
			$attrs['alt'] = $a[1];
		}
		$inner = '<figure class="wp-block-image"><img src="' . esc_url( $attrs['url'] ?? '' ) . '" alt="' . esc_attr( $attrs['alt'] ?? '' ) . '"/></figure>';
		return hlx_block( 'core/image', $attrs, $inner );
	}
	if ( preg_match( '/^<hr\b/i', $tag ) ) {
		return hlx_block( 'core/separator', array(), '<hr class="wp-block-separator"/>' );
	}
	if ( preg_match( '/^<br\b/i', $tag ) ) {
		return hlx_block_paragraph( '' );
	}

	// 段落
	if ( preg_match( '/^<p\b[^>]*>(.*)<\/p>$/is', $tag, $m ) ) {
		$inner = trim( $m[1] );
		if ( '' === $inner ) {
			return '';
		}
		// 段落里只有图片 → 单独抽成 image 块
		if ( preg_match( '/^<img\b/i', $inner ) ) {
			return hlx_html_tag_to_block( $inner );
		}
		return hlx_block_paragraph( $inner );
	}

	// 标题：heading 块 supports.className=true，save() 会自动加 wp-block-heading class
	if ( preg_match( '/^<h([1-6])\b[^>]*>(.*)<\/h[1-6]>$/is', $tag, $m ) ) {
		$level = (int) $m[1];
		$text  = trim( wp_strip_all_tags( $m[2] ) );
		if ( '' === $text ) {
			return '';
		}
		return hlx_block( 'core/heading', array( 'level' => $level ), '<h' . $level . ' class="wp-block-heading">' . esc_html( $text ) . '</h' . $level . '>' );
	}

	// 引用
	if ( preg_match( '/^<blockquote\b[^>]*>(.*)<\/blockquote>$/is', $tag, $m ) ) {
		$inner = trim( $m[1] );
		return hlx_block( 'core/quote', array(), '<blockquote class="wp-block-quote">' . $inner . '</blockquote>' );
	}

	// 代码
	if ( preg_match( '/^<pre\b[^>]*>(.*)<\/pre>$/is', $tag, $m ) ) {
		$code = html_entity_decode( trim( $m[1] ), ENT_QUOTES, 'UTF-8' );
		return hlx_block( 'core/code', array(), '<pre class="wp-block-code"><code>' . esc_html( $code ) . '</code></pre>' );
	}

	// 列表
	if ( preg_match( '/^<(ul|ol)\b[^>]*>(.*)<\/\1>$/is', $tag, $m ) ) {
		$ordered = 'ol' === strtolower( $m[1] );
		$items   = '';
		if ( preg_match_all( '/<li\b[^>]*>(.*?)<\/li>/is', $m[2], $li, PREG_SET_ORDER ) ) {
			foreach ( $li as $item ) {
				$items .= "\n" . '<li>' . trim( $item[1] ) . '</li>';
			}
		}
		$attrs = $ordered ? array( 'ordered' => true ) : array();
		$tag_name = $ordered ? 'ol' : 'ul';
		return hlx_block( 'core/list', $attrs, '<' . $tag_name . ' class="wp-block-list">' . $items . "\n" . '</' . $tag_name . '>' );
	}

	// 其余（div/table/figure 等）→ 自定义 HTML 区块，原样保留
	return hlx_block_html( $tag );
}

/* ==================================================================
 * 5. 图片处理
 * ================================================================== */

/**
 * 并发下载多张图片到临时文件。
 *
 * 用 WP 内置 Requests 的 request_multiple —— 多张图同时下载，
 * 比逐张 download_url() 快 3-5 倍。
 *
 * @param array $urls 图片地址数组。
 * @return array url => 临时文件路径（失败的不在结果里）
 */
function hlx_parallel_download_images( array $urls ): array {
	$urls = array_values( array_unique( array_filter( $urls ) ) );
	if ( ! $urls ) {
		return array();
	}

	$results = array();

	// 优先用 Requests 并发；不可用时退回串行
	$requests_class = '';
	if ( class_exists( '\WpOrg\Requests\Requests' ) ) {
		$requests_class = '\WpOrg\Requests\Requests';
	} elseif ( class_exists( 'Requests' ) ) {
		$requests_class = 'Requests'; // WP 5.x 及更早
	}

	if ( '' !== $requests_class && method_exists( $requests_class, 'request_multiple' ) ) {
		$requests = array();
		foreach ( $urls as $i => $url ) {
			$requests[ $i ] = array( 'url' => $url, 'type' => 'GET', 'transport' => null );
		}
		try {
			$responses = call_user_func(
				array( $requests_class, 'request_multiple' ),
				$requests,
				array( 'timeout' => 20, 'verify' => false )
			);
			foreach ( $responses as $i => $resp ) {
				if ( is_object( $resp ) && ! empty( $resp->success ) && ! empty( $resp->body ) ) {
					$tmp = wp_tempnam( 'hlx-img' );
					if ( $tmp && false !== file_put_contents( $tmp, $resp->body ) ) {
						$results[ $urls[ $i ] ] = $tmp;
					}
				}
			}
			return $results;
		} catch ( Throwable $e ) {
			hlx_log( '并发下载失败，回退串行：' . $e->getMessage(), 'error' );
		}
	}

	// 串行兜底
	foreach ( $urls as $url ) {
		$tmp = download_url( $url, 15 );
		if ( ! is_wp_error( $tmp ) ) {
			$results[ $url ] = $tmp;
		}
	}
	return $results;
}

/**
 * 查找已下载过的同一张图片（按 URL hash）。
 *
 * 同一个图被多篇帖子引用时复用附件，避免重复下载、重复占空间。
 *
 * @param string $url 图片地址。
 * @return int 附件 ID（没有则 0）
 */
function hlx_find_image_by_hash( string $url ): int {
	$hash = md5( strtolower( trim( $url ) ) );
	$ids  = get_posts(
		array(
			'post_type'      => 'attachment',
			'post_status'    => 'any',
			'posts_per_page' => 1,
			'fields'         => 'ids',
			'no_found_rows'  => true,
			'meta_key'       => '_hlx_img_hash', // phpcs:ignore WordPress.DB.SlowDBQuery
			'meta_value'     => $hash, // phpcs:ignore WordPress.DB.SlowDBQuery
		)
	);
	return $ids ? (int) $ids[0] : 0;
}

/**
 * 通过 WP 标准媒体接口入库。
 * 站点若配置本地存储则存本地；若安装了 OSS/COS/七牛/S3 等储存桶插件，
 * 这些插件通过拦截 upload_dir 实现，标准媒体流程天然跟随，插件无需感知后端。
 *
 * @return int|false 附件ID
 */
function hlx_sideload_image( string $url, int $post_id, string $prefetched_tmp = '' ): int|false {
	require_once ABSPATH . 'wp-admin/includes/media.php';
	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/image.php';

	// 已并发下载好 → 直接用临时文件；否则现场下载
	if ( '' !== $prefetched_tmp && file_exists( $prefetched_tmp ) ) {
		$tmp = $prefetched_tmp;
	} else {
		$tmp = download_url( $url, 20 );
		if ( is_wp_error( $tmp ) ) {
			hlx_log( '图片下载失败：' . $url, 'error' );
			return false;
		}
	}

	$file_array = array(
		'name'     => basename( wp_parse_url( $url, PHP_URL_PATH ) ),
		'tmp_name' => $tmp,
	);
	$file_array['type'] = wp_check_filetype( $file_array['name'] );

	// 跳过缩略图生成：WordPress 默认会为每张图生成 4-6 种尺寸（GD 压缩，0.3-1s/张），
	// 采集场景通常不需要那么多尺寸，跳过可显著提速
	$skip_sizes = '1' === (string) hlx_opt( 'img_fast_size', '0' );
	$size_filter = null;
	if ( $skip_sizes ) {
		$size_filter = static function ( $sizes ) {
			return array();
		};
		add_filter( 'intermediate_image_sizes_advanced', $size_filter, 99 );
	}

	$attachment_id = media_handle_sideload( $file_array, $post_id );

	if ( $skip_sizes && null !== $size_filter ) {
		remove_filter( 'intermediate_image_sizes_advanced', $size_filter, 99 );
	}

	// 打标记：便于日后识别/清理本插件下载的图片
	if ( ! is_wp_error( $attachment_id ) ) {
		update_post_meta( (int) $attachment_id, '_hlx_image', 1 );
		// URL 指纹：用于跨文章复用同一张图，避免重复下载
		update_post_meta( (int) $attachment_id, '_hlx_img_hash', md5( strtolower( trim( $url ) ) ) );
	}
	if ( is_wp_error( $attachment_id ) ) {
		hlx_log( '图片入库失败：' . $url . ' - ' . $attachment_id->get_error_message(), 'error' );
		if ( '' === $prefetched_tmp && file_exists( $tmp ) ) {
			@unlink( $tmp );
		}
		return false;
	}
	return (int) $attachment_id;
}

/**
 * 按策略处理正文图片：
 * site   = 跟随站点上传机制（本地 / 储存桶）
 * remote = 保持远程外链
 */
function hlx_process_images( int $post_id, string $content ): string {
	if ( 'site' !== (string) hlx_opt( 'img_strategy', 'site' ) ) {
		return $content;
	}

	preg_match_all( '/https?:\/\/[^\s"\'<>\\\\]+\.(?:jpg|jpeg|png|gif|webp)/i', $content, $matches );
	if ( empty( $matches[0] ) ) {
		return $content;
	}

	$map   = array();
	$count = 0;
	foreach ( array_unique( $matches[0] ) as $img ) {
		if ( $count >= 10 ) {
			break;
		}
		$attachment_id = hlx_sideload_image( $img, $post_id );
		if ( $attachment_id ) {
			$url = wp_get_attachment_url( $attachment_id );
			if ( $url ) {
				$map[ $img ] = $url;
				$count++;
			}
		}
	}
	if ( ! $map ) {
		return $content;
	}

	// 区块内容：为 core/image 块补上附件 ID 属性，保证 Gutenberg 里图片可正常编辑/替换
	// 注意：必须先处理块属性，再做全文替换，否则属性里的 url 已被替换掉，匹配不到原地址
	if ( hlx_is_block_content( $content ) ) {
		require_once ABSPATH . 'wp-admin/includes/media.php';
		$content = preg_replace_callback(
			'/<!-- wp:image (\{.*?\}) -->/s',
			static function ( $m ) use ( $map ) {
				$attrs = json_decode( $m[1], true );
				if ( ! is_array( $attrs ) || empty( $attrs['url'] ) ) {
					return $m[0];
				}
				$old = $attrs['url'];
				if ( ! isset( $map[ $old ] ) ) {
					return $m[0];
				}
				$attrs['url'] = $map[ $old ];
				$attachment_id = attachment_url_to_postid( $attrs['url'] );
				if ( $attachment_id ) {
					$attrs['id'] = (int) $attachment_id;
				}
				return '<!-- wp:image ' . wp_json_encode( $attrs, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . ' -->';
			},
			$content
		);
	}

	return strtr( $content, $map );
}

/**
 * 设置特色图
 */
function hlx_set_thumbnail( int $post_id, string $url ): void {
	$attachment_id = hlx_sideload_image( $url, $post_id );
	if ( $attachment_id ) {
		set_post_thumbnail( $post_id, $attachment_id );
		update_post_meta( $attachment_id, '_wp_attachment_image_alt', get_the_title( $post_id ) );
	}
}

/* ==================================================================
 * 5. 发布
 * ================================================================== */

/**
 * 子比主题付费配置 meta key（官方文档确认）。
 *
 * 付费配置保存在 post meta `posts_zibpay`，是一个数组。
 * 官方文档：zibpay-paid-download.mdx / shortcodes.mdx
 */
function hlx_zibll_pay_meta_key(): string {
	return 'posts_zibpay';
}

/**
 * 探测子比主题是否启用。
 */
function hlx_zibll_active(): bool {
	return function_exists( 'zibpay_is_paid' )
		|| function_exists( 'zib_get_option' )
		|| ( defined( 'ZIBLL_VERSION' ) && ZIBLL_VERSION );
}

/**
 * 给文章写入子比付费属性。
 *
 * 按官方字段结构写入 `posts_zibpay`：
 *   pay_type      1=付费阅读  2=付费资源/下载
 *   pay_modo      0=现金      points=积分
 *   pay_price     现金执行价
 *   vip_1_price   VIP1 价格，填 0 即「VIP 免费」
 *   vip_2_price   VIP2 价格，填 0 即「VIP 免费」
 *   pay_download  资源下载列表（link/more/name/class…）
 *
 * @param int   $post_id 文章 ID。
 * @param array $args    pay / price / vip_free / download_url / download_name。
 */
function hlx_apply_zibll_pay_meta( int $post_id, array $args ): void {
	if ( ! hlx_zibll_active() ) {
		return;
	}

	$pay      = ! empty( $args['pay'] );
	$price    = isset( $args['price'] ) ? (float) $args['price'] : 0.0;
	$vip_free = ! empty( $args['vip_free'] );

	// 保留文章上已有的付费配置（VIP、下载列表等），只覆盖我们管理的字段
	$meta = get_post_meta( $post_id, hlx_zibll_pay_meta_key(), true );
	if ( ! is_array( $meta ) ) {
		$meta = array();
	}

	if ( $pay ) {
		$meta['pay_type']  = 1;   // 付费阅读（1=付费阅读 2=付费下载 5=付费图 6=付费视频）
		$meta['pay_modo']  = '0'; // 现金（'points'=积分）
		$meta['pay_price'] = $price;

		if ( $vip_free ) {
			// VIP 价格填 0 表示该级会员免费
			$meta['vip_1_price'] = 0;
			$meta['vip_2_price'] = 0;
		} else {
			$meta['vip_1_price'] = $price;
			$meta['vip_2_price'] = $price;
		}
	} else {
		// 不开启付费：主题判断 empty($pay_mate['pay_type']) || 'no' === $pay_mate['pay_type'] 即为关闭。
		// 正确做法是整体覆盖为 pay_type='no'（主题保存时会 array_merge 旧值，只传部分字段会残留旧配置）。
		$meta = array( 'pay_type' => 'no' );
	}

	// 资源下载列表（付费下载 pay_type=2 时由主题渲染下载盒）
	// 支持多个下载链接：$args['downloads'] = [ ['url'=>..,'label'=>..], ... ]
	$downloads = array();

	if ( ! empty( $args['downloads'] ) && is_array( $args['downloads'] ) ) {
		foreach ( $args['downloads'] as $item ) {
			$u = trim( (string) ( $item['url'] ?? '' ) );
			if ( '' === $u ) {
				continue;
			}
			$downloads[] = array(
				'link'     => $u,
				'name'     => ! empty( $item['label'] ) ? $item['label'] : __( '立即下载', 'huluxia2wp' ),
				'more'     => ! empty( $args['download_code'] ) ? '提取码: ' . $args['download_code'] : '',
				'copy_key' => '',
				'copy_val' => '',
				'icon'     => 'fa fa-cloud-download',
				'class'    => 'c-blue',
			);
		}
	} elseif ( ! empty( $args['download_url'] ) ) {
		// 兼容旧参数：单个链接
		$downloads[] = array(
			'link'     => $args['download_url'],
			'name'     => ! empty( $args['download_name'] ) ? $args['download_name'] : __( '立即下载', 'huluxia2wp' ),
			'more'     => ! empty( $args['download_code'] ) ? '提取码: ' . $args['download_code'] : '',
			'copy_key' => '',
			'copy_val' => '',
			'icon'     => 'fa fa-cloud-download',
			'class'    => 'c-blue',
		);
	}

	if ( $downloads ) {
		$meta['pay_download'] = $downloads;
	}

	update_post_meta( $post_id, hlx_zibll_pay_meta_key(), $meta );

	// 主题同步的辅助字段（用于列表排序/筛选），官方文档说明它们由 posts_zibpay 派生
	update_post_meta( $post_id, 'zibpay_type', (int) ( $meta['pay_type'] ?? 0 ) );
	update_post_meta( $post_id, 'zibpay_modo', (string) ( $meta['pay_modo'] ?? '0' ) );
	if ( $pay && $price > 0 ) {
		update_post_meta( $post_id, 'zibpay_price', $price );
	} else {
		delete_post_meta( $post_id, 'zibpay_price' );
	}

	// 主题提供过滤器时让它自己补充（如 zib_add_pay_meta_box_meta）
	if ( has_filter( 'zib_add_pay_meta_box_meta' ) ) {
		/**
		 * 允许子比主题自己补充/规范化付费 meta。
		 *
		 * @param array $args    付费参数。
		 * @param int   $post_id 文章 ID。
		 */
		apply_filters( 'zib_add_pay_meta_box_meta', $meta, $post_id );
	}
}

/**
 * 生成预览用的文章结构（不落库）。
 *
 * @param array $post 帖子数据。
 * @return string 文章 markup
 */
function hlx_build_preview( array $post ): string {
	$detail = isset( $post['detail'] ) ? $post['detail'] : '';
	$html   = wpautop( $detail );
	$html   = hlx_rewrite_content( $html );

	$body = hlx_html_to_blocks( $html );

	if ( ! empty( $post['images'] ) && is_array( $post['images'] ) ) {
		$imgs = array();
		foreach ( array_slice( $post['images'], 0, 6 ) as $img ) {
			$imgs[] = array( 'url' => hlx_https_url( $img ), 'alt' => $post['title'] ?? '', 'id' => 0 );
		}
		$body .= hlx_block_gallery( $imgs );
	}

	$info   = hlx_build_app_info_block( $post );
	$button = hlx_block_button( __( '⬇ 点此下载', 'huluxia2wp' ), ! empty( $post['appUrl'] ) ? $post['appUrl'] : '#' );

	$hide_type = (string) hlx_opt( 'hide_type', 'payshow' );
	if ( 'none' !== $hide_type ) {
		$button = hlx_block_hidecontent( $hide_type, $button, (string) hlx_opt( 'hide_password', '' ) );
	}

	return $info . $button;
}

/**
 * 设置文章特色图。
 *
 * 有本地附件就用附件；远程外链模式下若没有附件，
 * 则下载第一张图存成本地附件（只下 1 张，成本低）。
 *
 * @param int    $post_id 文章 ID。
 * @param array  $entries 图片条目。
 * @return int 附件 ID
 */
function hlx_set_featured_image( int $post_id, array $entries ): int {
	if ( ! $entries ) {
		return 0;
	}

	// 已有本地附件 → 直接设
	foreach ( $entries as $e ) {
		$id = (int) ( $e['id'] ?? 0 );
		if ( $id ) {
			set_post_thumbnail( $post_id, $id );
			return $id;
		}
	}

	// 远程外链模式：下第一张当特色图
	if ( '1' !== (string) hlx_opt( 'featured_download', '1' ) ) {
		return 0;
	}

	$first = (string) ( $entries[0]['url'] ?? '' );
	if ( '' === $first ) {
		return 0;
	}

	// 已经是代理地址 → 取回原始地址
	if ( false !== strpos( $first, 'hlx_img_proxy' ) ) {
		$q = wp_parse_url( $first, PHP_URL_QUERY );
		parse_str( (string) $q, $params );
		if ( ! empty( $params['url'] ) ) {
			$first = (string) $params['url'];
		}
	}

	$existing = hlx_find_image_by_hash( $first );
	if ( $existing ) {
		set_post_thumbnail( $post_id, $existing );
		return $existing;
	}

	$att_id = hlx_sideload_image( $first, $post_id );
	if ( $att_id ) {
		set_post_thumbnail( $post_id, $att_id );
		hlx_log( sprintf( '🖼 文章 #%d 已设置特色图（附件 %d）', $post_id, $att_id ) );
	}
	return $att_id;
}

/**
 * 生成文章摘要（SEO description）。
 *
 * 取正文开头有实质内容的部分，剔除废话行，长度控制在 120-160 字。
 *
 * @param string $html 正文 HTML。
 * @param string $title 标题（正文太短时补标题）。
 * @return string
 */
function hlx_build_excerpt( string $html, string $title = '' ): string {
	$text = trim( wp_strip_all_tags( $html ) );
	$text = preg_replace( '/\s+/u', ' ', $text );
	$text = trim( $text );

	if ( '' === $text ) {
		return function_exists( 'mb_substr' ) ? mb_substr( $title, 0, 150 ) : substr( $title, 0, 150 );
	}

	$len = function_exists( 'mb_strlen' ) ? mb_strlen( $text ) : ( preg_match_all( '/./us', $text ) ?: strlen( $text ) );
	if ( $len > 150 ) {
		$cut = function_exists( 'mb_substr' ) ? mb_substr( $text, 0, 150 ) : substr( $text, 0, 150 );
		// 尽量断在句号/逗号处（无 mbstring 时用正则取最后一个）
		$pos = false;
		if ( function_exists( 'mb_strrpos' ) ) {
			$pos = mb_strrpos( $cut, '。' );
			if ( false === $pos || $pos < 60 ) {
				$pos = mb_strrpos( $cut, '，' );
			}
		} else {
			if ( preg_match_all( '/[。，]/u', $cut, $pm, PREG_OFFSET_CAPTURE ) ) {
				$last = end( $pm[0] );
				if ( is_array( $last ) && $last[1] > 60 ) {
					$pos = $last[1];
				}
			}
		}
		if ( false !== $pos && $pos > 60 ) {
			$cut = function_exists( 'mb_substr' ) ? mb_substr( $cut, 0, $pos + 1 ) : substr( $cut, 0, $pos + 4 );
		} else {
			$cut .= '…';
		}
		$text = $cut;
	}

	return $text;
}

/**
 * 确保分类法术语存在，返回 term_id（不存在则自动创建）。
 *
 * @param string $taxonomy 分类法（category / topics）。
 * @param string $name     术语名称。
 * @param int    $parent   父级 term_id。
 * @return int|0
 */
function hlx_ensure_term( string $taxonomy, string $name, int $parent = 0 ): int {
	$name = trim( $name );
	if ( '' === $name ) {
		return 0;
	}

	$existing = term_exists( $name, $taxonomy, $parent > 0 ? $parent : 0 );
	if ( $existing ) {
		return is_array( $existing ) ? (int) ( $existing['term_id'] ?? 0 ) : (int) $existing;
	}

	$result = wp_insert_term( $name, $taxonomy, $parent > 0 ? array( 'parent' => $parent ) : array() );
	if ( is_wp_error( $result ) ) {
		// 并发下可能已被创建，再查一次
		$existing = term_exists( $name, $taxonomy );
		if ( $existing ) {
			return is_array( $existing ) ? (int) ( $existing['term_id'] ?? 0 ) : (int) $existing;
		}
		hlx_log( sprintf( '创建 %s 术语失败 [%s]：%s', $taxonomy, $name, $result->get_error_message() ), 'error' );
		return 0;
	}

	hlx_log( sprintf( '+ 自动创建 %s「%s」', 'topics' === $taxonomy ? '专题' : '分类', $name ) );
	return (int) ( $result['term_id'] ?? 0 );
}

/**
 * 给文章分配分类与专题（自动创建缺失的）。
 *
 * 专题 = 子比自定义分类法 topics（层级式）。
 * 专题来源：葫芦侠板块名 + 标题里的【标签】。
 *
 * @param int   $article_id 文章 ID。
 * @param array $post       帖子数据（含 catTitle / title）。
 */
function hlx_assign_terms( int $article_id, array $post ): void {
	$board_title = isset( $post['catTitle'] ) ? trim( (string) $post['catTitle'] ) : '';

	// ── WP 分类 ──
	$category_ids = array();

	// 固定分类（后台指定）
	$fixed_cat = (int) hlx_opt( 'wp_category', 0 );
	if ( $fixed_cat > 0 ) {
		$category_ids[] = $fixed_cat;
	}

	// 按板块名自动创建分类
	if ( '1' === (string) hlx_opt( 'auto_category', '1' ) && '' !== $board_title ) {
		$term_id = hlx_ensure_term( 'category', $board_title );
		if ( $term_id ) {
			$category_ids[] = $term_id;
		}
	}

	// 按标题【标签】创建子分类（挂在板块分类下）
	$title_tags = array();
	if ( ! empty( $post['title'] ) && preg_match_all( '/【([^】]+)】/u', $post['title'], $matches ) ) {
		$title_tags = array_slice( array_filter( array_map( 'trim', $matches[1] ) ), 0, 3 );
	}

	$parent_for_children = 0;
	if ( '1' === (string) hlx_opt( 'auto_category_tags', '0' ) && $title_tags && $board_title ) {
		$parent_for_children = hlx_ensure_term( 'category', $board_title );
	}

	$tag_names = array();
	if ( $title_tags ) {
		if ( '1' === (string) hlx_opt( 'auto_category_tags', '0' ) && $parent_for_children ) {
			// 作为板块子分类
			foreach ( $title_tags as $tag_name ) {
				$term_id = hlx_ensure_term( 'category', $tag_name, $parent_for_children );
				if ( $term_id ) {
					$category_ids[] = $term_id;
				}
			}
		} else {
			// 作为文章标签
			$tag_names = $title_tags;
		}
	}

	if ( $category_ids ) {
		wp_set_post_categories( $article_id, array_unique( $category_ids ), false );
	}
	if ( $tag_names ) {
		wp_set_post_tags( $article_id, $tag_names, false );
	}

	// ── 子比专题（topics 分类法）──
	if ( '1' === (string) hlx_opt( 'auto_topics', '1' ) ) {
		$topic_names = array();

		// 板块名作为专题
		if ( '1' === (string) hlx_opt( 'auto_topics_board', '1' ) && '' !== $board_title ) {
			$topic_names[] = $board_title;
		}

		// 标题【标签】作为子专题
		if ( '1' === (string) hlx_opt( 'auto_topics_tags', '1' ) && $title_tags ) {
			$board_term_id = '' !== $board_title ? hlx_ensure_term( 'topics', $board_title ) : 0;
			foreach ( array_slice( $title_tags, 0, 2 ) as $tag_name ) {
				$term_id = hlx_ensure_term( 'topics', $tag_name, $board_term_id );
				if ( $term_id ) {
					$topic_names[] = $tag_name;
				}
			}
		}

		if ( $topic_names ) {
			$term_ids = array();
			foreach ( array_unique( $topic_names ) as $name ) {
				$term_id = hlx_ensure_term( 'topics', $name );
				if ( $term_id ) {
					$term_ids[] = $term_id;
				}
			}
			if ( $term_ids ) {
				wp_set_object_terms( $article_id, array_unique( $term_ids ), 'topics', false );
			}
		}
	}
}

/**
 * 是否已发布过该帖子（去重）
 */
function hlx_post_exists( int $post_id ): bool {
	$query = new WP_Query(
		array(
			'post_type'              => 'post',
			'post_status'            => 'any',
			'fields'                 => 'ids',
			'posts_per_page'         => 1,
			'no_found_rows'          => true,
			'update_post_meta_cache' => false,
			'meta_key'               => '_hlx_post_id',
			'meta_value'             => (string) $post_id,
		)
	);
	return $query->have_posts();
}

/**
 * 发布单篇帖子
 *
 * @return int|false 文章ID
 */
function hlx_publish_post( array $post ): int|false {
	$post_id = isset( $post['postID'] ) ? (int) $post['postID'] : 0;
	if ( ! $post_id ) {
		return false;
	}
	if ( hlx_post_exists( $post_id ) ) {
		return false;
	}

	$t_start = microtime( true );

	// 先拉详情（appUrl/图片/正文都只在详情接口里返回，列表接口没有）
	$detail = isset( $post['detail'] ) ? $post['detail'] : '';
	if ( ! empty( $post['need_detail'] ) ) {
		$detail_post = hlx_post_detail( $post_id );
		if ( $detail_post ) {
			$detail = isset( $detail_post['detail'] ) ? $detail_post['detail'] : $detail;
			if ( ! empty( $detail_post['images'] ) ) {
				$post['images'] = $detail_post['images'];
			}
			foreach ( array( 'appUrl', 'appName', 'appVersion', 'appSize', 'appIntroduce' ) as $field ) {
				if ( ! empty( $detail_post[ $field ] ) && empty( $post[ $field ] ) ) {
					$post[ $field ] = $detail_post[ $field ];
				}
			}
		}
	}

	$t_detail = microtime( true );

	// 先建文章骨架（后续图片入库需要 post_id）
	$category_id = (int) hlx_opt( 'wp_category', 0 );
	$status      = 'draft' === (string) hlx_opt( 'post_status', 'publish' ) ? 'draft' : 'publish';
	$timestamp   = ! empty( $post['createTime'] ) ? (int) ( $post['createTime'] / 1000 ) : time();

	$article_id = wp_insert_post(
		array(
			'post_title'    => hlx_rewrite_title( isset( $post['title'] ) ? $post['title'] : '' ),
			'post_content'  => '',
			'post_status'   => $status,
			'post_type'     => 'post',
			'post_category' => $category_id ? array( $category_id ) : array(),
			'post_date'     => date_i18n( 'Y-m-d H:i:s', $timestamp ),
		),
		true
	);

	if ( is_wp_error( $article_id ) ) {
		hlx_log( '文章写入失败：' . $article_id->get_error_message(), 'error' );
		return false;
	}

	// 图片入库（跟随站点存储机制），拿到真实附件 ID 用于图库块
	$image_entries = array();
	$excerpt       = ''; // SEO 摘要，正文处理完后回填
	$image_urls    = array_slice( (array) ( $post['images'] ?? array() ), 0, 9 );
	$post_title    = isset( $post['title'] ) ? $post['title'] : '';
	$img_fail = 0;
	if ( 'site' === (string) hlx_opt( 'img_strategy', 'site' ) ) {
		$https_urls = array_map( 'hlx_https_url', $image_urls );

		// 先做去重查询：已有同一张图就直接复用，不下载不占空间
		$reused     = array();
		$need_dl    = array();
		foreach ( $https_urls as $img_url ) {
			$existing_id = hlx_find_image_by_hash( $img_url );
			if ( $existing_id ) {
				$reused[ $img_url ] = $existing_id;
			} else {
				$need_dl[] = $img_url;
			}
		}

		// 并发下载仍需下载的图片（比逐张快 3-5 倍）
		$prefetched = $need_dl ? hlx_parallel_download_images( $need_dl ) : array();

		foreach ( $https_urls as $img_url ) {
			// 已有同一张图 → 复用附件
			if ( isset( $reused[ $img_url ] ) ) {
				$image_entries[] = array(
					'url' => wp_get_attachment_url( $reused[ $img_url ] ),
					'alt' => $post_title,
					'id'  => $reused[ $img_url ],
				);
				continue;
			}

			$tmp           = isset( $prefetched[ $img_url ] ) ? $prefetched[ $img_url ] : '';
			$attachment_id = hlx_sideload_image( $img_url, $article_id, $tmp );
			if ( $attachment_id ) {
				$image_entries[] = array(
					'url' => wp_get_attachment_url( $attachment_id ),
					'alt' => $post_title,
					'id'  => $attachment_id,
				);
			} else {
				// 入库失败：降级为远程外链，图片至少能显示
				$image_entries[] = array( 'url' => $img_url, 'alt' => $post_title, 'id' => 0 );
				$img_fail++;
			}
			// 清理临时文件
			if ( '' !== $tmp && file_exists( $tmp ) ) {
				@unlink( $tmp );
			}
		}
		if ( $img_fail ) {
			hlx_log( sprintf( '⚠ 文章 #%d 有 %d/%d 张图片入库失败，已降级为外链（运行诊断查看原因）', $article_id, $img_fail, count( $image_urls ) ), 'error' );
		}
	} else {
		// 远程外链模式：无 id
		$use_proxy = '1' === (string) hlx_opt( 'img_proxy', '0' );
		foreach ( $image_urls as $img_url ) {
			$img_url = hlx_https_url( $img_url );
			if ( $use_proxy ) {
				$img_url = hlx_proxy_img_url( $img_url );
			}
			$image_entries[] = array( 'url' => $img_url, 'alt' => $post_title, 'id' => 0 );
		}
		if ( $use_proxy ) {
			hlx_log( sprintf( 'ℹ 文章 #%d 图片走本站代理（规避图床防盗链）', $article_id ) );
		}
	}

	$t_img = microtime( true );

	// 正文：伪原创 → 提取网盘链接 → 跳过判断 → 内容过滤 → 转区块
	// 顺序关键：跳过判断必须在提取之后，否则正文网盘帖会被误判"无下载链接"
	$html = wpautop( $detail );

	// appUrl 缺失时从正文提取网盘/下载链接兜底
	// 正文可能有多个下载链接（百度盘 + 夸克 + 蓝奏…），必须全部提取
	$extracted       = '';
	$extract_code    = '';
	$extracted_links = array();
	if ( empty( $post['appUrl'] ) ) {
		$extracted_links = hlx_extract_download_links( $html );
		if ( $extracted_links ) {
			$extracted      = $extracted_links[0]['url'];
			$post['appUrl'] = $extracted;
			$extract_code   = hlx_extract_code( $html );
			hlx_log( sprintf(
				'+ 从正文提取到 %d 个下载链接：%s%s',
				count( $extracted_links ),
				implode( ' / ', array_map( static function ( $l ) {
					return $l['label'] . ' ' . $l['url'];
				}, $extracted_links ) ),
				'' !== $extract_code ? '（提取码 ' . $extract_code . '）' : ''
			) );
		}
	} else {
		// 应用帖自带 appUrl 时，也检查正文是否还有额外网盘链接
		$extra = hlx_extract_download_links( $html );
		if ( $extra ) {
			$extracted_links = $extra;
		}
	}

	$is_image_post = hlx_is_image_post( $post );
	$skip_reason = hlx_skip_reason( $post );
	if ( null !== $skip_reason ) {
		hlx_log( sprintf( '- 跳过[%s]：%s', $skip_reason, isset( $post['title'] ) ? $post['title'] : '' ) );
		// 清掉刚建的空文章骨架，避免残留草稿
		wp_delete_post( $article_id, true );
		return false;
	}

	list( $html, $filter_hits ) = hlx_filter_content( $html, $extracted );
	// 废话过滤：模板话术 / 纯符号行 / 空洞短句
	list( $html, $junk_removed ) = hlx_filter_junk( $html );
	if ( $junk_removed ) {
		$filter_hits += $junk_removed;
	}
	$html = hlx_dedup_lines( $html );
	if ( $filter_hits ) {
		hlx_log( sprintf( '内容过滤命中 %d 处', $filter_hits ) );
	}

	// 链接已提取进隐藏区 → 删掉正文里原来的链接段（否则访客直接从正文复制，隐藏无意义）
	// 删除正文里所有已提取的链接（多个链接必须全部删，不能只删第一个）
	$all_urls = array();
	if ( $extracted_links ) {
		$all_urls = array_column( $extracted_links, 'url' );
	} elseif ( '' !== $extracted ) {
		$all_urls = array( $extracted );
	}
	if ( $all_urls ) {
		list( $html, $removed_lines ) = hlx_remove_download_lines( $html, $all_urls );
		if ( $removed_lines ) {
			hlx_log( sprintf( '+ 已从正文删除原下载链接 %d 处（共 %d 个链接）', $removed_lines, count( $all_urls ) ) );
		}
	}
	$html = hlx_rewrite_content( $html );

	$body = '';
	if ( '1' === (string) hlx_opt( 'gutenberg_blocks', '1' ) ) {
		$body = hlx_html_to_blocks( $html );
	} else {
		$body = hlx_add_img_referrer_policy( $html );
	}

	// 图库：core/gallery 区块（一张图也用图库样式，前后台统一）
	if ( $image_entries ) {
		if ( $is_image_post ) {
			$body .= hlx_block_paragraph(
				sprintf(
					'<strong>%s</strong>（%d 张）',
					esc_html__( '图片资源', 'huluxia2wp' ),
					count( $image_entries )
				)
			);
		}
		$body .= hlx_block_gallery( $image_entries );
	}

	// 特色图（列表页/SEO 都用得上）
	if ( '1' === (string) hlx_opt( 'featured_image', '1' ) ) {
		hlx_set_featured_image( $article_id, $image_entries );
	} else {
		// 关闭时只保留原始封面地址
		if ( ! empty( $post['images'][0] ) ) {
			update_post_meta( $article_id, '_hlx_cover_url', hlx_https_url( $post['images'][0] ) );
		}
	}

	// SEO 摘要：取过滤后的正文开头，内容干净
	if ( '1' === (string) hlx_opt( 'auto_excerpt', '1' ) ) {
		$excerpt = hlx_build_excerpt( $html, isset( $post['title'] ) ? $post['title'] : '' );
		if ( '' !== $excerpt ) {
			wp_update_post( array( 'ID' => $article_id, 'post_excerpt' => $excerpt ) );
		}
	}

	// 下载信息块（高亮代码）+ 隐藏的下载按钮
	$download_block = '';
	if ( ! empty( $post['appUrl'] ) ) {
		$info_block = hlx_build_app_info_block( $post, $extract_code );

		// 下载按钮：多个链接就每个一个按钮
		$btn_links = $extracted_links;
		if ( ! $btn_links && ! empty( $post['appUrl'] ) ) {
			$btn_links = array(
				array(
					'url'   => $post['appUrl'],
					'label' => ! empty( $post['appName'] ) ? $post['appName'] : '',
				),
			);
		}
		$button = hlx_block_buttons( $btn_links );

		// 下载按钮整体藏在子比隐藏内容块里
		$hide_type = (string) hlx_opt( 'hide_type', 'payshow' );
		if ( 'none' !== $hide_type ) {
			$download_block = hlx_block_hidecontent( $hide_type, $button, (string) hlx_opt( 'hide_password', '' ) );
		} else {
			$download_block = $button;
		}
		$label = '';
		if ( ! $is_image_post && '1' === (string) hlx_opt( 'show_download_label', '1' ) ) {
			$label = hlx_block_paragraph( '<strong>' . esc_html__( '下载地址：', 'huluxia2wp' ) . '</strong>' );
		}
		$download_block = $label . $info_block . $download_block;
	} else {
		// 无下载链接时不输出下载区
		$download_block = '';
	}

	$body .= $download_block;

	// 版权尾注：可选（默认关闭——大多数采集场景不想要来源声明）
	if ( '1' === (string) hlx_opt( 'footer_note', '0' ) ) {
		$body .= hlx_block_paragraph( '<em>' . esc_html__( '本文采集自葫芦侠三楼，版权归原作者所有。', 'huluxia2wp' ) . '</em>' );
	}

	wp_update_post(
		array(
			'ID'           => $article_id,
			'post_content' => $body,
		)
	);

	// 元数据
	update_post_meta( $article_id, '_hlx_post_id', $post_id );
	// 内容指纹：供「同步原帖改动」快速比对，避免无意义更新
	update_post_meta( $article_id, '_hlx_content_hash', md5( (string) ( $post['detail'] ?? '' ) ) );
	update_post_meta( $article_id, '_hlx_reply_count', isset( $post['commentCount'] ) ? $post['commentCount'] : 0 );
	update_post_meta( $article_id, '_hlx_praise', isset( $post['praise'] ) ? $post['praise'] : 0 );
	if ( ! empty( $post['user']['nick'] ) ) {
		update_post_meta( $article_id, '_hlx_author', $post['user']['nick'] );
	}

	// 特色图（真正的 WordPress 特色图，列表页/SEO 都用得上）
	// 统一在图片处理完成后设置，避免重复下载；此处只留原始封面地址备用
	if ( ! empty( $post['images'][0] ) ) {
		update_post_meta( $article_id, '_hlx_cover_url', hlx_https_url( $post['images'][0] ) );
	}

	// 分类 / 专题 / 标签（自动创建）
	hlx_assign_terms( $article_id, $post );

	// 阶段耗时（排查慢在哪）
	$t_end = microtime( true );
	if ( '1' === (string) hlx_opt( 'log_timing', '1' ) ) {
		hlx_log( sprintf(
			'⏱ 耗时明细：详情 %.1fs · 图片 %.1fs · 处理 %.1fs · 合计 %.1fs',
			$t_detail - $t_start,
			$t_img - $t_detail,
			$t_end - $t_img,
			$t_end - $t_start
		) );
	}

	// 子比付费属性
	$pay_enabled = '1' === (string) hlx_opt( 'zibll_pay_enabled', '1' );
	if ( $pay_enabled && ! hlx_zibll_active() ) {
		hlx_log( '⚠ 未检测到子比主题，付费属性与隐藏效果不会生效', 'error' );
		$pay_enabled = false;
	}
	if ( $pay_enabled ) {
		hlx_apply_zibll_pay_meta(
			$article_id,
			array(
				'pay'           => true,
				'price'         => (float) hlx_opt( 'zibll_pay_price', '0' ),
				'vip_free'      => '1' === (string) hlx_opt( 'zibll_vip_free', '0' ),
				'download_url'  => ! empty( $post['appUrl'] ) ? $post['appUrl'] : '',
				'download_name' => ! empty( $post['appName'] ) ? $post['appName'] : '',
				'download_code' => $extract_code,
				'downloads'     => $btn_links,
			)
		);
	}

	return (int) $article_id;
}

/* ==================================================================
 * 6. 采集主流程
 * ================================================================== */

/**
 * Cron / CLI 上下文的 KSES 保护。
 *
 * WP-Cron / CLI 执行时当前用户没有 unfiltered_html 权限，
 * kses_init_filters() 会把 wp_filter_post_kses 挂到 content_save_pre，
 * 导致 Gutenberg 块属性（含 data-*、style、class）被过滤，块结构损坏。
 *
 * 这里临时切换到管理员身份执行采集，结束后还原。
 */
function hlx_run_with_admin( callable $callback ): mixed {
	$original_user = get_current_user_id();

	// 找一个有 unfiltered_html 的管理员
	$admins = get_users(
		array(
			'role'    => 'administrator',
			'number'  => 1,
			'fields'  => 'ID',
			'orderby' => 'ID',
		)
	);
	if ( $admins ) {
		wp_set_current_user( (int) $admins[0] );
	}

	try {
		return $callback();
	} finally {
		wp_set_current_user( $original_user );
	}
}

/**
 * 采集并发布
 *
 * @param int|null $limit 覆盖每板块篇数。
 * @return int 发布数量
 */
function hlx_crawl_all( ?int $limit = null ): int {
	// 防重入锁
	if ( get_transient( 'hlx_running_lock' ) ) {
		hlx_log( '上一次采集尚未结束，本次跳过' );
		return 0;
	}
	set_transient( 'hlx_running_lock', time(), 300 );

	// Cron / CLI 下需管理员身份，避免 KSES 过滤掉 Gutenberg 块属性
	return (int) hlx_run_with_admin(
		static function () use ( $limit ): int {
			return hlx_crawl_all_inner( $limit );
		}
	);
}

/**
 * 采集并发布的实际实现（在管理员身份下运行）。
 */
function hlx_crawl_all_inner( ?int $limit = null ): int {
	$cats = array_filter( array_map( 'intval', explode( ',', (string) hlx_opt( 'categories', '43' ) ) ) );
	$per  = $limit ? (int) $limit : (int) hlx_opt( 'per_run', 20 );
	$per  = max( 1, min( 200, $per ) );

	$with_detail = '1' === (string) hlx_opt( 'with_detail', '1' );

	// 启用了任何依赖详情数据的跳过规则（无下载/无图片/最短正文）时，
	// 必须拉取详情 —— appUrl/图片/全文都只在详情接口里返回
	$needs_detail_rules = '1' === (string) hlx_opt( 'skip_no_download', '0' )
		|| '1' === (string) hlx_opt( 'skip_no_images', '0' )
		|| (int) hlx_opt( 'min_content_length', 0 ) > 0;
	if ( ! $with_detail && $needs_detail_rules ) {
		$with_detail = true;
	}

	$keywords    = trim( (string) hlx_opt( 'keywords', '' ) );
	$banned      = trim( (string) hlx_opt( 'banned', '' ) );
	$cat_map     = hlx_categories();

	$published    = 0;
	$scanned      = 0;
	$dup          = 0;
	$skipped_junk = 0;
	$skipped_cold = 0;
	$reasons   = array(); // 原因 => 次数
	$banned_hit = 0;
	$kw_miss    = 0;
	$published_titles = array();

	foreach ( $cats as $cat_id ) {
		$cat_name = $cat_map[ $cat_id ] ?? (string) $cat_id;
		$start    = 0;
		$got      = 0;
		while ( $got < $per ) {
			$posts = hlx_post_list( $cat_id, $start );
			if ( ! $posts ) {
				if ( 0 === $start ) {
					hlx_log( sprintf( '⚠ 板块 [%s] 未取到任何帖子（接口无数据）', $cat_name ) );
				}
				break;
			}
			foreach ( $posts as $post ) {
				if ( $got >= $per ) {
					break;
				}
				$title = isset( $post['title'] ) ? $post['title'] : '';

				// ── 列表阶段预过滤：垃圾帖 / 不够热门的直接跳过，
				//    省掉详情接口请求（列表里已有热度字段）──
				// 图片资源帖豁免（列表里就有 images 字段，足够判定）
				$is_img_post = hlx_is_image_post( $post );
				if ( ! $is_img_post && hlx_is_junk_post( $post ) ) {
					$skipped_junk++;
					continue;
				}
				if ( ! $is_img_post && '1' === (string) hlx_opt( 'hot_only', '0' ) && ! hlx_is_hot_post( $post ) ) {
					$skipped_cold++;
					continue;
				}

				// 标题白名单
				if ( $keywords ) {
					$hit = false;
					foreach ( explode( ',', $keywords ) as $keyword ) {
						$keyword = trim( $keyword );
						if ( $keyword && hlx_contains( $title, $keyword ) ) {
							$hit = true;
							break;
						}
					}
					if ( ! $hit ) {
						$kw_miss++;
						continue;
					}
				}
				// 标题黑名单
				if ( $banned ) {
					$skip = false;
					foreach ( explode( ',', $banned ) as $keyword ) {
						$keyword = trim( $keyword );
						if ( $keyword && hlx_contains( $title, $keyword ) ) {
							$skip = true;
							break;
						}
					}
					if ( $skip ) {
						$banned_hit++;
						continue;
					}
				}

				$post['need_detail'] = $with_detail;
				$post['catTitle']    = isset( $cat_map[ $cat_id ] ) ? $cat_map[ $cat_id ] : '';

				$result = hlx_publish_post( $post );
				$got++;
				$scanned++;
				do_action( 'hlx_crawl_progress', array(
					'scanned'   => $scanned,
					'published' => $published,
					'title'     => $title,
					'ok'        => (bool) $result,
				) );
				if ( $result ) {
					$published++;
					$published_titles[] = $title;
					hlx_log( sprintf( '✓ 发布 [%s] %s%s', $cat_name, $title, $is_image_post ? '（图片资源帖）' : '' ) );
				} elseif ( hlx_post_exists( (int) $post['postID'] ) ) {
					$dup++;
				} else {
					$reason = hlx_skip_reason( $post ) ?? '未知原因';
					$reasons[ $reason ] = ( $reasons[ $reason ] ?? 0 ) + 1;
				}
				usleep( 500000 );
			}
			$start += 20;
			// 翻页深度可配置（默认 10 页 = 200 条）
			$max_pages = max( 1, min( 100, (int) hlx_opt( 'max_pages', '10' ) ) );
			if ( $page >= $max_pages ) {
				break;
			}
		}
	}

	delete_transient( 'hlx_running_lock' );

	// 汇总：写日志 + 存 option 供后台提示展示
	$summary_parts = array( sprintf( '发布 %d', $published ) );
	if ( ! empty( $skipped_junk ) ) {
		$summary_parts[] = sprintf( '垃圾帖过滤 %d', $skipped_junk );
	}
	if ( ! empty( $skipped_cold ) ) {
		$summary_parts[] = sprintf( '不够热门 %d', $skipped_cold );
	}
	if ( $dup ) {
		$summary_parts[] = sprintf( '重复 %d', $dup );
	}
	foreach ( $reasons as $reason => $count ) {
		$summary_parts[] = sprintf( '%s %d 篇', $reason, $count );
	}
	if ( $kw_miss ) {
		$summary_parts[] = sprintf( '标题不含关键词 %d', $kw_miss );
	}
	if ( $banned_hit ) {
		$summary_parts[] = sprintf( '命中黑名单 %d', $banned_hit );
	}
	$summary = implode('，', $summary_parts );
	hlx_log( '本轮结束：' . $summary );
	update_option( 'hlx_last_summary', $summary, false );

	do_action( 'hlx_crawl_done', $published, $summary );

	return $published;
}

/* ==================================================================
 * 7. 定时任务
 * ================================================================== */

/**
 * 注册自定义 Cron 间隔（必须在计划事件前注册）
 */
function hlx_cron_schedules( array $schedules ): array {
	$hours = max( 1, (int) hlx_opt( 'interval_hours', 6 ) );
	$name  = hlx_cron_schedule_name();
	$schedules[ $name ] = array(
		'interval' => $hours * HOUR_IN_SECONDS,
		'display'  => sprintf( __( '每 %d 小时', 'huluxia2wp' ), $hours ),
	);
	return $schedules;
}
add_filter( 'cron_schedules', 'hlx_cron_schedules' );

/**
 * 间隔名称（随小时数变化，便于改间隔后重排）
 */
function hlx_cron_schedule_name(): string {
	return 'hlx_every_' . max( 1, (int) hlx_opt( 'interval_hours', 6 ) ) . 'h';
}

/**
 * 安排定时任务
 */
function hlx_schedule_event(): void {
	$name = hlx_cron_schedule_name();
	if ( ! wp_next_scheduled( HLX_CRON_HOOK ) ) {
		wp_schedule_event( time() + 300, $name, HLX_CRON_HOOK );
	}
}
add_action( 'init', 'hlx_schedule_event' );

/**
 * Cron 回调
 */
function hlx_cron_callback(): void {
	if ( function_exists( 'set_time_limit' ) ) {
		@set_time_limit( 0 );
	}
	hlx_crawl_all();
}
add_action( HLX_CRON_HOOK, 'hlx_cron_callback' );

/**
 * 重新排期（保存设置后调用）
 */
function hlx_reschedule_event(): void {
	wp_clear_scheduled_hook( HLX_CRON_HOOK );
	wp_schedule_event( time() + 300, hlx_cron_schedule_name(), HLX_CRON_HOOK );
}

/* ==================================================================
 * 7.6 后台任务队列（关页面也能继续跑）
 * ================================================================== */

/**
 * 读取任务状态。
 */
function hlx_task_state(): array {
	$state = get_option( HLX_TASK_OPTION, array() );
	return is_array( $state ) ? $state : array();
}

/**
 * 写入任务状态。
 */
function hlx_task_set( array $state ): void {
	update_option( HLX_TASK_OPTION, $state, false );
}

/**
 * 局部更新任务状态。
 */
function hlx_task_update( array $patch ): void {
	$state = array_merge( hlx_task_state(), $patch );
	$state['updated_at'] = time();
	hlx_task_set( $state );
}

/**
 * 新建任务。
 */
function hlx_task_create( string $type, array $params ): array {
	$id    = 'task_' . gmdate( 'YmdHis' ) . '_' . substr( md5( (string) wp_rand() ), 0, 6 );
	$state = array(
		'id'          => $id,
		'token'       => wp_generate_password( 32, false, false ),
		'type'        => $type,
		'params'      => $params,
		'status'      => 'queued',
		'message'     => '已排队，等待服务器执行…',
		'scanned'     => 0,
		'published'   => 0,
		'skipped'     => 0,
		'dup'         => 0,
		'summary'     => '',
		'log'         => array(),
		'published_titles' => array(),
		'skipped_titles'   => array(),
		'started_at'  => 0,
		'finished_at' => 0,
		'heartbeat'   => time(),
		'updated_at'  => time(),
	);
	hlx_task_set( $state );
	return $state;
}

/**
 * 任务进度回调。
 */
function hlx_task_on_progress( array $p ): void {
	$state = hlx_task_state();
	$log   = isset( $state['log'] ) && is_array( $state['log'] ) ? $state['log'] : array();

	$ok    = $p['ok'] ?? null;           // null = 正在处理中
	$title = (string) ( $p['title'] ?? '' );
	if ( null === $ok ) {
		$icon = '⏳ ';
	} elseif ( $ok ) {
		$icon = '✓ ';
	} else {
		$icon = '· ';
	}
	$log[] = array(
		'time' => current_time( 'mysql' ),
		'msg'  => $icon . $title,
	);
	if ( count( $log ) > 60 ) {
		$log = array_slice( $log, -60 );
	}

	// 已发布 / 未发布清单（各最多 60 条，避免 option 膨胀）
	$pub  = isset( $state['published_titles'] ) && is_array( $state['published_titles'] ) ? $state['published_titles'] : array();
	$skip = isset( $state['skipped_titles'] ) && is_array( $state['skipped_titles'] ) ? $state['skipped_titles'] : array();
	if ( true === $ok && '' !== $title ) {
		$pub[] = $title;
		if ( count( $pub ) > 60 ) {
			$pub = array_slice( $pub, -60 );
		}
	} elseif ( false === $ok && '' !== $title ) {
		$skip[] = $title;
		if ( count( $skip ) > 60 ) {
			$skip = array_slice( $skip, -60 );
		}
	}

	hlx_task_update( array(
		'scanned'          => (int) ( $p['scanned'] ?? 0 ),
		'published'        => (int) ( $p['published'] ?? 0 ),
		'log'              => $log,
		'published_titles' => $pub,
		'skipped_titles'   => $skip,
		'heartbeat'        => time(),
		'message'          => sprintf( '采集中…已扫 %d 篇，发布 %d 篇', (int) ( $p['scanned'] ?? 0 ), (int) ( $p['published'] ?? 0 ) ),
	) );
	// 长任务续期运行锁
	set_transient( 'hlx_running_lock', time(), 600 );
}

/**
 * 任务完成回调。
 */
function hlx_task_on_done( int $published, string $summary ): void {
	hlx_task_update( array(
		'published' => $published,
		'summary'   => $summary,
		'heartbeat' => time(),
	) );
}

/**
 * 执行任务主体。
 */
function hlx_task_process( string $task_id ): void {
	$state = hlx_task_state();
	if ( empty( $state['id'] ) || $state['id'] !== $task_id ) {
		return;
	}
	if ( 'running' === ( $state['status'] ?? '' ) ) {
		return;
	}

	hlx_task_update( array(
		'status'     => 'running',
		'started_at' => time(),
		'heartbeat'  => time(),
		'message'    => '采集中…',
	) );

	// 不限时、不因客户端断开而中止
	@set_time_limit( 0 );
	@ini_set( 'max_execution_time', 0 );
	@ini_set( 'memory_limit', '512M' );
	ignore_user_abort( true );

	$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
	if ( $admins ) {
		wp_set_current_user( (int) $admins[0] );
	}

	add_action( 'hlx_crawl_progress', 'hlx_task_on_progress', 10, 1 );
	add_action( 'hlx_crawl_done', 'hlx_task_on_done', 10, 2 );

	try {
		if ( 'manual' === ( $state['type'] ?? '' ) ) {
			$items  = isset( $state['params']['items'] ) && is_array( $state['params']['items'] ) ? $state['params']['items'] : array();
			$result = hlx_collect_items( $items );
			hlx_task_update( array(
				'published'   => (int) $result['ok'],
				'dup'         => (int) $result['dup'],
				'skipped'     => (int) $result['skip'],
				'summary'     => sprintf( '发布 %d，重复 %d，跳过 %d', $result['ok'], $result['dup'], $result['skip'] ),
				'status'      => 'done',
				'message'     => '采集完成',
				'finished_at' => time(),
				'heartbeat'   => time(),
			) );
		} else {
			$count = isset( $state['params']['count'] ) ? (int) $state['params']['count'] : 0;
			$count = $count > 0 ? $count : (int) hlx_opt( 'per_run', 20 );
			hlx_crawl_all( $count );
			$now = hlx_task_state();
			hlx_task_update( array(
				'summary'     => (string) get_option( 'hlx_last_summary', '' ),
				'status'      => 'done',
				'message'     => '采集完成',
				'finished_at' => time(),
				'heartbeat'   => time(),
				'published'   => (int) ( $now['published'] ?? 0 ),
			) );
		}
	} catch ( Throwable $e ) {
		hlx_task_update( array(
			'status'      => 'error',
			'message'     => '任务出错：' . $e->getMessage(),
			'finished_at' => time(),
			'heartbeat'   => time(),
		) );
	}

	delete_transient( 'hlx_running_lock' );
}

/**
 * 派发任务到后台。
 */
function hlx_task_dispatch( string $task_id ): void {
	$state = hlx_task_state();
	$token = (string) ( $state['token'] ?? '' );
	if ( ! $token ) {
		return;
	}

	wp_remote_post(
		admin_url( 'admin-ajax.php' ),
		array(
			'timeout'   => 0.01,
			'blocking'  => false,
			'sslverify' => false,
			'body'      => array(
				'action'  => 'hlx_task_worker',
				'token'   => $token,
				'task_id' => $task_id,
			),
		)
	);

	if ( ! wp_next_scheduled( HLX_TASK_HOOK ) ) {
		wp_schedule_single_event( time() + 60, HLX_TASK_HOOK );
	}
}

/**
 * Cron 兜底执行器。
 */
function hlx_task_cron_fallback(): void {
	$state = hlx_task_state();
	if ( empty( $state['id'] ) ) {
		return;
	}
	$status = (string) ( $state['status'] ?? '' );
	if ( 'done' === $status || 'error' === $status ) {
		return;
	}
	// 仍在跑（心跳新鲜）就不干预
	if ( 'running' === $status && ( time() - (int) ( $state['heartbeat'] ?? 0 ) ) < 180 ) {
		return;
	}
	hlx_task_process( (string) $state['id'] );
}
add_action( HLX_TASK_HOOK, 'hlx_task_cron_fallback' );

/**
 * 图片代理：转发远程图片，规避图床防盗链。
 *
 * 浏览器直连葫芦侠图床时带 Referer 会被 403，图片裂掉。
 * 走本站代理转发时，服务端请求不带 Referer，可以正常返回。
 *
 * 用法：<img src="https://你的域名/wp-admin/admin-ajax.php?action=hlx_img_proxy&url=编码后的图片地址">
 */
function hlx_ajax_img_proxy(): void {
	$url = isset( $_GET['url'] ) ? esc_url_raw( wp_unslash( $_GET['url'] ) ) : '';
	if ( '' === $url ) {
		status_header( 400 );
		exit;
	}

	// 只允许代理葫芦侠图床，避免变成开放代理
	$host = (string) wp_parse_url( $url, PHP_URL_HOST );
	if ( ! preg_match( '/(^|\.)(u1|cdn\d*|img\d*)\.huluxia\.com$/i', $host )
		&& ! preg_match( '/huluxia\.com$/i', $host ) ) {
		status_header( 403 );
		exit;
	}

	$tmp = download_url( $url, 20 );
	if ( is_wp_error( $tmp ) ) {
		status_header( 502 );
		exit;
	}

	$type = wp_check_filetype( $tmp );
	$mime = ! empty( $type['type'] ) ? $type['type'] : 'image/jpeg';

	header( 'Content-Type: ' . $mime );
	header( 'Content-Length: ' . filesize( $tmp ) );
	header( 'Cache-Control: public, max-age=31536000, immutable' );
	header( 'X-Content-Type-Options: nosniff' );
	readfile( $tmp );
	@unlink( $tmp );
	exit;
}
add_action( 'wp_ajax_hlx_img_proxy', 'hlx_ajax_img_proxy' );

/**
 * 把远程图片地址转成本站代理地址。
 */
function hlx_proxy_img_url( string $url ): string {
	if ( '' === $url ) {
		return $url;
	}
	// add_query_arg 会对参数做 urlencode，这里不能再预先 rawurlencode，否则会双重编码
	return add_query_arg(
		array(
			'action' => 'hlx_img_proxy',
			'url'    => $url,
		),
		admin_url( 'admin-ajax.php' )
	);
}

/**
 * 更新已发布的采集文章（同步原帖最新内容，保持原文章 ID）。
 *
 * 与重新发布不同：不会新建文章，只覆盖内容，评论/浏览量都保留。
 *
 * @param int $article_id 本地文章 ID。
 * @return array ['ok'=>bool,'msg'=>string]
 */
function hlx_update_published_post( int $article_id ): array {
	$origin = (int) get_post_meta( $article_id, '_hlx_post_id', true );
	if ( ! $origin ) {
		return array( 'ok' => false, 'msg' => '不是采集文章（缺少来源标记）' );
	}

	$detail = hlx_post_detail( $origin );
	if ( ! $detail || empty( $detail['detail'] ) ) {
		return array( 'ok' => false, 'msg' => '拉取原帖失败' );
	}

	// 记录旧内容指纹：相同则说明原帖没更新，直接跳过（省全部后续处理）
	$old_hash = (string) get_post_meta( $article_id, '_hlx_content_hash', true );
	$new_hash = md5( (string) $detail['detail'] );
	if ( '' !== $old_hash && $old_hash === $new_hash ) {
		return array( 'ok' => true, 'changed' => false, 'msg' => '原帖无变化' );
	}

	$html = wpautop( $detail['detail'] );

	// 提取下载链接（多链接）
	$extracted_links = hlx_extract_download_links( $html );
	$extracted       = '';
	if ( $extracted_links ) {
		$extracted = $extracted_links[0]['url'];
	} elseif ( ! empty( $detail['appUrl'] ) ) {
		$extracted = $detail['appUrl'];
	}
	$extract_code = hlx_extract_code( $html );

	// 过滤 + 改写
	list( $html, $hits ) = hlx_filter_content( $html, $extracted );
	list( $html, $junk ) = hlx_filter_junk( $html );
	$html = hlx_dedup_lines( $html );
	$html = hlx_rewrite_content( $html );

	// 删除正文里的原链接
	$all_urls = $extracted_links ? array_column( $extracted_links, 'url' ) : ( $extracted ? array( $extracted ) : array() );
	if ( $all_urls ) {
		list( $html, $removed ) = hlx_remove_download_lines( $html, $all_urls );
	}

	// 组装正文
	$body = '';
	if ( '1' === (string) hlx_opt( 'gutenberg_blocks', '1' ) ) {
		$body = hlx_html_to_blocks( $html );
	} else {
		$body = hlx_add_img_referrer_policy( $html );
	}

	// 图片（复用已下载的附件）
	$image_entries = array();
	$image_urls    = array_slice( (array) ( $detail['images'] ?? array() ), 0, 9 );
	$post_title    = isset( $detail['title'] ) ? $detail['title'] : '';
	foreach ( $image_urls as $img_url ) {
		$img_url = hlx_https_url( $img_url );
		$att_id  = hlx_find_image_by_hash( $img_url );
		if ( ! $att_id ) {
			$att_id = hlx_sideload_image( $img_url, $article_id );
		}
		if ( $att_id ) {
			$image_entries[] = array(
				'url' => wp_get_attachment_url( $att_id ),
				'alt' => $post_title,
				'id'  => $att_id,
			);
		} else {
			$image_entries[] = array( 'url' => $img_url, 'alt' => $post_title, 'id' => 0 );
		}
	}
	if ( $image_entries ) {
		$body .= hlx_block_gallery( $image_entries );
	}

	// 下载区
	if ( $extracted ) {
		$info   = hlx_build_app_info_block( $detail, $extract_code );
		$btns   = $extracted_links ? $extracted_links : array( array( 'url' => $extracted, 'label' => $detail['appName'] ?? '' ) );
		$button = hlx_block_buttons( $btns );
		$hide   = (string) hlx_opt( 'hide_type', 'payshow' );
		if ( 'none' !== $hide ) {
			$button = hlx_block_hidecontent( $hide, $button, (string) hlx_opt( 'hide_password', '' ) );
		}
		$label = '1' === (string) hlx_opt( 'show_download_label', '1' )
			? hlx_block_paragraph( '<strong>' . esc_html__( '下载地址：', 'huluxia2wp' ) . '</strong>' )
			: '';
		$body .= $label . $info . $button;
	}

	// 标题有变化就同步
	$update = array(
		'ID'           => $article_id,
		'post_content' => $body,
	);
	if ( ! empty( $detail['title'] ) ) {
		$update['post_title'] = hlx_rewrite_title( $detail['title'] );
	}
	// 摘要同步
	if ( '1' === (string) hlx_opt( 'auto_excerpt', '1' ) ) {
		$ex = hlx_build_excerpt( $html, $detail['title'] ?? '' );
		if ( '' !== $ex ) {
			$update['post_excerpt'] = $ex;
		}
	}

	$ok = wp_update_post( $update );
	if ( ! $ok || is_wp_error( $ok ) ) {
		return array( 'ok' => false, 'msg' => '写入失败' );
	}

	update_post_meta( $article_id, '_hlx_content_hash', $new_hash );
	update_post_meta( $article_id, '_hlx_updated_at', time() );

	// 付费 meta 同步
	if ( '1' === (string) hlx_opt( 'zibll_pay_enabled', '1' ) && $extracted ) {
		hlx_apply_zibll_pay_meta(
			$article_id,
			array(
				'pay'           => true,
				'price'         => (float) hlx_opt( 'zibll_pay_price', '0' ),
				'vip_free'      => '1' === (string) hlx_opt( 'zibll_vip_free', '0' ),
				'download_url'  => $extracted,
				'download_name' => ! empty( $detail['appName'] ) ? $detail['appName'] : '',
				'download_code' => $extract_code,
				'downloads'     => $extracted_links ? $extracted_links : array(),
			)
		);
	}

	// 分类/专题同步
	hlx_assign_terms( $article_id, $detail );

	hlx_log( sprintf( '🔄 更新文章 #%d（来源帖 %d）内容有变化', $article_id, $origin ) );

	return array( 'ok' => true, 'changed' => true, 'msg' => '已更新' );
}

/* ==================================================================
 * 9.5 在线更新
 * ================================================================== */

/**
 * 默认更新源地址。
 *
 * 返回格式（JSON）：
 * {
 *   "version": "1.20.0",
 *   "url": "http://.../huluxia2wp.zip",
 *   "sha256": "文件 SHA-256",
 *   "date": "2026-12-06",
 *   "note": "更新说明"
 * }
 */
function hlx_update_manifest_url(): string {
	$url = trim( (string) hlx_opt( 'update_manifest_url', '' ) );
	if ( '' === $url ) {
		// 默认走 GitHub Releases（公网可达）；自建服务器请在下方填写公网地址
		$url = 'https://api.github.com/repos/maizll/huluxia2wp/releases/latest';
	}
	return $url;
}

/**
 * 比较两个版本号。
 *
 * @return int -1 旧 / 0 相同 / 1 新
 */
function hlx_version_compare( string $a, string $b ): int {
	$pa = array_map( 'intval', explode( '.', preg_replace( '/[^0-9.].*$/', '', $a ) ) );
	$pb = array_map( 'intval', explode( '.', preg_replace( '/[^0-9.].*$/', '', $b ) ) );
	for ( $i = 0; $i < 3; $i++ ) {
		$va = $pa[ $i ] ?? 0;
		$vb = $pb[ $i ] ?? 0;
		if ( $va !== $vb ) {
			return $va > $vb ? 1 : -1;
		}
	}
	return 0;
}

/**
 * 内联 SVG 图标（Tabler Icons，MIT 协议）。
 *
 * @param string $name 图标名。
 * @param int    $size 尺寸 px。
 * @return string
 */
function hlx_icon( string $name, int $size = 18 ): string {
	static $icons = array(
		'download'  => '<path d="M4 4v6a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-6" /><path d="M12 4v6" /><path d="M10 8l2 2 2-2" /><path d="M4 16v2a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-2" /><path d="M10 19l2 2 2-2" />',
		'hand'      => '<path d="M8 13v-7a1.5 1.5 0 0 1 3 0v6" /><path d="M11 11.5v-5a1.5 1.5 0 0 1 3 0v6" /><path d="M14 12v-3a1.5 1.5 0 0 1 3 0v6" /><path d="M17 13v-1a1.5 1.5 0 0 1 3 0v3c0 4.5-2 7-6 7c-3.5 0-5-1-7-4l-3-5c-.5-1 .2-2.5 1.5-2.5c.8 0 1.5.5 2 1.5l1 2" />',
		'broom'     => '<path d="M19 3.75l-7.5 7.5" /><path d="M11 7l5 5" /><path d="M6 21l-3-3l8.5-8.5l3 3z" /><path d="M14 15l4 4" /><path d="M19 21v-4" /><path d="M21 19h-4" />',
		'palette'   => '<path d="M12 3a9 9 0 0 0 0 18c1.7 0 3-.5 3-2c0-1.5-1-2-1-3c0-1.5 1-2 3-2h2a3 3 0 0 0 3-3c0-5-4.5-8-10-8z" /><circle cx="7.5" cy="10.5" r="1" /><circle cx="12" cy="7.5" r="1" /><circle cx="16.5" cy="10.5" r="1" />',
		'chart'     => '<path d="M4 20h16" /><rect x="5" y="12" width="3" height="7" rx="1" /><rect x="10.5" y="8" width="3" height="11" rx="1" /><rect x="16" y="4" width="3" height="15" rx="1" />',
		'folder'    => '<path d="M5 5h4l2 2h8a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2h-12a2 2 0 0 1-2-2v-10a2 2 0 0 1 2-2z" />',
		'info'      => '<circle cx="12" cy="12" r="9" /><path d="M12 8h.01" /><path d="M11 12h1v4h1" />',
		'list'      => '<path d="M9 6l11 0" /><path d="M9 12l11 0" /><path d="M9 18l11 0" /><path d="M5 6l0 .01" /><path d="M5 12l0 .01" /><path d="M5 18l0 .01" />',
		'rocket'    => '<path d="M4 13a8 8 0 0 1 7 7a6 6 0 0 0 3-5a9 9 0 0 0 6-8a3 3 0 0 0-3-3a9 9 0 0 0-8 6a6 6 0 0 0-5 3" /><path d="M7 14a6 6 0 0 0-3 6a6 6 0 0 0 6-3" /><circle cx="15" cy="9" r="1" />',
		'eye'       => '<path d="M2 12a10 10 0 1 0 20 0a10 10 0 1 0-20 0" transform="scale(.9) translate(1.3 1.3)" /><circle cx="12" cy="12" r="2.5" />',
		'refresh'   => '<path d="M20 11a8 8 0 1 0-2.3 5.3" /><path d="M20 4v5h-5" />',
		'upload'    => '<path d="M4 17v2a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-2" /><path d="M7 9l5-5l5 5" /><path d="M12 4v12" />',
		'trash'     => '<path d="M4 7h16" /><path d="M10 11v6" /><path d="M14 11v6" /><path d="M5 7l1 12a2 2 0 0 0 2 2h8a2 2 0 0 0 2-2l1-12" /><path d="M9 7v-3a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v3" />',
		'settings'  => '<circle cx="12" cy="12" r="3" /><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.9l.1.1a2 2 0 1 1-2.9 2.9l-.1-.1a1.7 1.7 0 0 0-1.9-.3a1.7 1.7 0 0 0-1 1.5v.2a2 2 0 1 1-4 0v-.2a1.7 1.7 0 0 0-1-1.5a1.7 1.7 0 0 0-1.9.3l-.1.1a2 2 0 1 1-2.9-2.9l.1-.1a1.7 1.7 0 0 0 .3-1.9a1.7 1.7 0 0 0-1.5-1h-.2a2 2 0 1 1 0-4h.2a1.7 1.7 0 0 0 1.5-1a1.7 1.7 0 0 0-.3-1.9l-.1-.1a2 2 0 1 1 2.9-2.9l.1.1a1.7 1.7 0 0 0 1.9.3h.1a1.7 1.7 0 0 0 1-1.5v-.2a2 2 0 1 1 4 0v.2a1.7 1.7 0 0 0 1 1.5a1.7 1.7 0 0 0 1.9-.3l.1-.1a2 2 0 1 1 2.9 2.9l-.1.1a1.7 1.7 0 0 0-.3 1.9v.1a1.7 1.7 0 0 0 1.5 1h.2a2 2 0 1 1 0 4h-.2a1.7 1.7 0 0 0-1.5 1z" />',
		'shield'    => '<path d="M12 3l8 3v6c0 5-3.5 8.5-8 10c-4.5-1.5-8-5-8-10v-6z" /><path d="M9 12l2 2l4-4" />',
		'search'    => '<circle cx="10" cy="10" r="6" /><path d="M21 21l-6.5-6.5" />',
		'clock'     => '<circle cx="12" cy="12" r="9" /><path d="M12 7v5l3 3" />',
		'sync'      => '<path d="M4 10a8 8 0 0 1 14-4" /><path d="M20 4v5h-5" /><path d="M20 14a8 8 0 0 1-14 4" /><path d="M4 20v-5h5" />',
		'check'     => '<path d="M5 12l5 5l10-10" />',
		'x'         => '<path d="M18 6l-12 12" /><path d="M6 6l12 12" />',
	);
	if ( ! isset( $icons[ $name ] ) ) {
		return '';
	}
	return '<svg xmlns="http://www.w3.org/2000/svg" width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" class="hlx-svg" aria-hidden="true">' . $icons[ $name ] . '</svg>';
}

/**
 * 是否已完成首次配置（向导）。
 *
 * 判断依据：已选板块 + 已设置分类 + 至少跑过一次。
 */
function hlx_needs_setup(): bool {
	// 用户点了「不再显示」
	if ( '1' === (string) hlx_opt( 'hide_wizard', '0' ) ) {
		return false;
	}
	$cats = trim( (string) hlx_opt( 'categories', '' ) );
	if ( '' === $cats ) {
		return true;
	}
	// 已经采集过文章 → 不再打扰
	if ( get_option( 'hlx_last_summary', '' ) ) {
		return false;
	}
	return false;
}

/**
 * 检查更新。
 *
 * @return array ['current'=>..,'latest'=>..,'has_update'=>bool,'url'=>..,'sha256'=>..,'note'=>..,'error'=>..]
 */
function hlx_check_update(): array {
	$result = array(
		'current'    => HLX_VERSION,
		'latest'     => '',
		'has_update' => false,
		'url'        => '',
		'sha256'     => '',
		'note'       => '',
		'date'       => '',
		'error'      => '',
	);

	$manifest_url = hlx_update_manifest_url();

	// GitHub Releases 源：https://api.github.com/repos/{owner}/{repo}/releases/latest
	if ( preg_match( '#api\.github\.com/repos/([^/]+)/([^/]+)/releases/latest#i', $manifest_url, $gm ) ) {
		return hlx_check_update_github( $gm[1], $gm[2] );
	}

	$response     = wp_remote_get(
		$manifest_url,
		array(
			'timeout'   => 15,
			'sslverify' => false,
			'headers'   => array( 'Accept' => 'application/json' ),
		)
	);

	if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
		// GitHub API 不可达（国内服务器常见）→ 回退 jsdelivr CDN 上的清单
		$fb = wp_remote_get( HLX_UPDATE_FALLBACK_MANIFEST, array( 'timeout' => 15, 'sslverify' => true ) );
		if ( is_wp_error( $fb ) || 200 !== (int) wp_remote_retrieve_response_code( $fb ) ) {
			$result['error'] = '无法连接更新源（GitHub 与 jsdelivr 均超时）';
			return $result;
		}
		$response = $fb;
	}

	$data = json_decode( wp_remote_retrieve_body( $response ), true );
	if ( ! is_array( $data ) || empty( $data['version'] ) ) {
		$result['error'] = '更新源数据格式错误';
		return $result;
	}

	$version = (string) $data['version'];
	// 版本号必须是纯数字点号格式，防注入
	if ( ! preg_match( '/^\d+(\.\d+)*$/', $version ) ) {
		$result['error'] = '更新源版本号格式非法';
		return $result;
	}

	$result['latest']     = $version;
	$result['url']        = isset( $data['url'] ) ? esc_url_raw( (string) $data['url'] ) : '';
	$result['sha256']     = isset( $data['sha256'] ) ? strtolower( trim( (string) $data['sha256'] ) ) : '';
	$result['note']       = isset( $data['note'] ) ? (string) $data['note'] : '';
	$result['date']       = isset( $data['date'] ) ? (string) $data['date'] : '';
	$result['has_update'] = hlx_version_compare( $version, HLX_VERSION ) > 0;

	return $result;
}

/**
 * 通过 GitHub Releases 检查更新。
 *
 * 约定：
 * - 仓库需创建 Release，tag 用版本号（v1.20.0 或 1.20.0 都行）
 * - Release 附件包含 huluxia2wp.zip 与 huluxia2wp.zip.sha256
 *
 * @param string $owner 仓库所有者。
 * @param string $repo  仓库名。
 * @return array 更新信息
 */
function hlx_check_update_github( string $owner, string $repo ): array {
	$result = array(
		'current'    => HLX_VERSION,
		'latest'     => '',
		'has_update' => false,
		'url'        => '',
		'sha256'     => '',
		'note'       => '',
		'date'       => '',
		'error'      => '',
	);

	$response = wp_remote_get(
		'https://api.github.com/repos/' . rawurlencode( $owner ) . '/' . rawurlencode( $repo ) . '/releases/latest',
		array(
			'timeout'   => 15,
			'sslverify' => true,
			'headers'   => array(
				'Accept'               => 'application/vnd.github+json',
				'User-Agent'           => 'huluxia2wp/' . HLX_VERSION,
				'X-GitHub-Api-Version' => '2022-11-28',
			),
		)
	);

	if ( is_wp_error( $response ) ) {
		$result['error'] = '无法连接 GitHub：' . $response->get_error_message();
		return $result;
	}

	$code = (int) wp_remote_retrieve_response_code( $response );
	if ( 404 === $code ) {
		$result['error'] = 'GitHub 仓库或 Release 不存在：' . $owner . '/' . $repo;
		return $result;
	}
	if ( $code && 200 !== $code ) {
		$result['error'] = 'GitHub 返回 HTTP ' . $code;
		return $result;
	}

	$data = json_decode( wp_remote_retrieve_body( $response ), true );
	if ( ! is_array( $data ) || empty( $data['tag_name'] ) ) {
		$result['error'] = 'GitHub 返回数据解析失败';
		return $result;
	}

	// 版本号：去掉 v 前缀
	$version = ltrim( (string) $data['tag_name'], 'vV' );
	if ( ! preg_match( '/^\d+(\.\d+)*$/', $version ) ) {
		$result['error'] = 'Release tag 格式非法（应为 v1.20.0）';
		return $result;
	}
	$result['latest'] = $version;
	$result['note']   = isset( $data['body'] ) ? (string) $data['body'] : '';
	$result['date']   = isset( $data['published_at'] ) ? substr( (string) $data['published_at'], 0, 10 ) : '';

	// 找 zip 附件与校验文件
	$zip_url = '';
	$sha_url = '';
	foreach ( (array) ( $data['assets'] ?? array() ) as $asset ) {
		$name = (string) ( $asset['name'] ?? '' );
		$url  = (string) ( $asset['browser_download_url'] ?? '' );
		if ( 'huluxia2wp.zip' === $name ) {
			$zip_url = $url;
		} elseif ( 'huluxia2wp.zip.sha256' === $name || 'sha256sum.txt' === $name ) {
			$sha_url = $url;
		}
	}

	// Release 正文里的 SHA 优先读取（正文随 API 一次请求返回，最可靠，不依赖第二次网络请求）
	if ( preg_match( '/\b[a-f0-9]{64}\b/i', (string) ( $data['body'] ?? '' ), $sm ) ) {
		$result['sha256'] = strtolower( $sm[0] );
	}

	if ( $zip_url ) {
		$result['url'] = esc_url_raw( $zip_url );
	} else {
		$result['error'] = 'Release 里没有 huluxia2wp.zip 附件';
		return $result;
	}

	if ( $sha_url && '' === $result['sha256'] ) {
		// 正文没有时才去拉校验文件（多一次网络请求，可能失败）
		$sres = wp_remote_get( $sha_url, array( 'timeout' => 10 ) );
		if ( ! is_wp_error( $sres ) ) {
			if ( preg_match( '/\b[a-f0-9]{64}\b/i', wp_remote_retrieve_body( $sres ), $sm2 ) ) {
				$result['sha256'] = strtolower( $sm2[0] );
			}
		}
	}

	if ( '' === $result['sha256'] ) {
		$result['error'] = '找不到 SHA-256 校验值（需要 huluxia2wp.zip.sha256 附件，或写在 Release 说明里）';
		return $result;
	}

	$result['has_update'] = hlx_version_compare( $version, HLX_VERSION ) > 0;

	return $result;
}

/**
 * 备份当前插件目录（用于回滚）。
 *
 * 逐文件复制（插件只有 4 个文件），不依赖文件系统 API。
 *
 * @return string 备份目录路径（失败返回空）
 */
function hlx_backup_plugin(): string {
	$uploads = wp_upload_dir();
	if ( ! empty( $uploads['error'] ) ) {
		return '';
	}

	$dir = trailingslashit( $uploads['basedir'] ) . 'hlx-backups/' . HLX_VERSION . '-' . gmdate( 'YmdHis' );
	if ( ! wp_mkdir_p( trailingslashit( $dir ) . 'plugin' ) ) {
		return '';
	}

	$copied = 0;
	foreach ( array( 'huluxia2wp.php', 'readme.txt', 'uninstall.php', 'index.php' ) as $name ) {
		$src = trailingslashit( HLX_PATH ) . $name;
		if ( file_exists( $src ) && @copy( $src, trailingslashit( $dir ) . 'plugin/' . $name ) ) {
			$copied++;
		}
	}

	// 至少备份到主文件即算成功（新装站点可能只有主文件）
	if ( $copied < 1 ) {
		return '';
	}

	// 清理旧备份：只保留最近 5 份，防止无限膨胀
	hlx_backup_cleanup( 5 );

	return $dir;
}

/**
 * 清理旧备份：按目录名（含时间戳）排序，保留最新 $keep 份。
 *
 * @param int $keep 保留份数。
 * @return int 删除的份数
 */
function hlx_backup_cleanup( int $keep = 5 ): int {
	$uploads = wp_upload_dir();
	if ( ! empty( $uploads['error'] ) ) {
		return 0;
	}
	$base = trailingslashit( $uploads['basedir'] ) . 'hlx-backups';
	if ( ! is_dir( $base ) ) {
		return 0;
	}

	$dirs = glob( trailingslashit( $base ) . '*-20*', GLOB_ONLYDIR );
	if ( ! $dirs || count( $dirs ) <= $keep ) {
		return 0;
	}

	sort( $dirs ); // 目录名 = 版本号-时间戳，字典序即创建顺序
	$removed = 0;
	$stale   = array_slice( $dirs, 0, count( $dirs ) - $keep );
	foreach ( $stale as $old ) {
		hlx_remove_dir( $old );
		$removed++;
	}

	if ( $removed ) {
		hlx_log( sprintf( '🧹 已清理 %d 份旧备份（保留最近 %d 份）', $removed, $keep ) );
	}
	return $removed;
}

/**
 * 递归复制目录（PHP 原生，不依赖文件系统 API）。
 */
function hlx_copy_dir( string $src, string $dst ): int {
	$n = 0;
	if ( ! is_dir( $dst ) ) {
		wp_mkdir_p( $dst );
	}
	$items = glob( rtrim( $src, '/\\' ) . '/*' );
	foreach ( (array) $items as $item ) {
		$name = basename( $item );
		$to   = rtrim( $dst, '/\\' ) . '/' . $name;
		if ( is_dir( $item ) ) {
			$n += hlx_copy_dir( $item, $to );
		} elseif ( @copy( $item, $to ) ) {
			$n++;
		}
	}
	return $n;
}

/**
 * 递归删除目录（PHP 原生）。
 */
function hlx_remove_dir( string $dir ): void {
	if ( ! is_dir( $dir ) ) {
		return;
	}
	$items = glob( rtrim( $dir, '/\\' ) . '/*' );
	foreach ( (array) $items as $item ) {
		if ( is_dir( $item ) ) {
			hlx_remove_dir( $item );
		} else {
			@unlink( $item );
		}
	}
	@rmdir( $dir );
}

/**
 * 执行更新：下载 → 校验 SHA-256 → 备份 → 解压到临时目录 → 逐文件替换。
 *
 * 全程 PHP 原生文件操作，不依赖 WP Upgrader / 文件系统 API，
 * 避免在部分主机上因凭据缺失触发致命错误。
 *
 * @param string $url    下载地址。
 * @param string $sha256 期望的 SHA-256。
 * @return array ['ok'=>bool,'message'=>string]
 */
function hlx_do_update( string $url, string $sha256 ): array {
	if ( '' === $url ) {
		return array( 'ok' => false, 'message' => '下载地址为空' );
	}

	// 缺 SHA 直接拒绝（安全第一，不进入下载流程）
	if ( '' === $sha256 ) {
		return array( 'ok' => false, 'message' => '更新源未提供 SHA-256，出于安全考虑拒绝更新' );
	}
	if ( ! preg_match( '/^[a-f0-9]{64}$/', $sha256 ) ) {
		return array( 'ok' => false, 'message' => 'SHA-256 格式非法' );
	}

	// 1) 下载；GitHub 直链失败（国内常见）→ 用写死的 jsdelivr 兜底地址
	$tmp = download_url( $url, 180 );
	if ( is_wp_error( $tmp ) ) {
		$tmp = download_url( HLX_UPDATE_FALLBACK_ZIP, 180 );
		if ( is_wp_error( $tmp ) ) {
			return array( 'ok' => false, 'message' => '下载失败：' . $tmp->get_error_message() . '（GitHub 与 jsdelivr 兜底均失败）' );
		}
		hlx_log( 'GitHub 直链不可达，已通过 jsdelivr 兜底下载' );
	}

	// 2) 校验 SHA-256（防篡改 / 防下载损坏）
	$real = hash_file( 'sha256', $tmp );
	if ( ! hash_equals( strtolower( $sha256 ), (string) $real ) ) {
		@unlink( $tmp );
		return array( 'ok' => false, 'message' => 'SHA-256 校验失败（文件可能已损坏或被篡改），已中止更新' );
	}

	// 3) 备份当前版本（回滚用）
	$backup = hlx_backup_plugin();
	if ( ! $backup ) {
		@unlink( $tmp );
		return array( 'ok' => false, 'message' => '备份失败，未执行更新（请检查 uploads 目录写入权限）' );
	}
	hlx_log( sprintf( '📦 更新前已备份到：%s', $backup ) );

	// 4) 解压到独立临时目录（不污染 wp-content 根目录）
	$extract_dir = get_temp_dir() . 'hlx-update-' . gmdate( 'YmdHis' ) . '-' . wp_rand( 1000, 9999 );
	if ( ! wp_mkdir_p( $extract_dir ) ) {
		@unlink( $tmp );
		return array( 'ok' => false, 'message' => '创建临时目录失败' );
	}

	$extracted = false;
	$err       = '';

	// 首选 PHP 原生 ZipArchive：不依赖 WP 文件系统 API（部分主机该 API 需要 FTP 凭据）
	if ( class_exists( 'ZipArchive' ) ) {
		$zip = new ZipArchive();
		$open = $zip->open( $tmp );
		if ( true === $open ) {
			$extracted = $zip->extractTo( $extract_dir );
			$zip->close();
			if ( ! $extracted ) {
				$err = 'ZipArchive 解压失败（检查临时目录写权限）';
			}
		} else {
			$err = '无法打开更新包（ZipArchive 错误码 ' . $open . '）';
		}
	}

	// 兜底：WP Upgrader 解压
	if ( ! $extracted ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';
		WP_Filesystem();
		global $wp_filesystem;
		if ( $wp_filesystem ) {
			$unzip = unzip_file( $tmp, $extract_dir );
			if ( ! is_wp_error( $unzip ) ) {
				$extracted = true;
			} else {
				$err = $unzip->get_error_message();
			}
		}
	}

	@unlink( $tmp );
	if ( ! $extracted ) {
		hlx_remove_dir( $extract_dir );
		return array( 'ok' => false, 'message' => '解压失败：' . $err . '（如持续出现，请联系主机商启用 php-zip 扩展）' );
	}

	// 5) 定位解压出的插件目录（含 huluxia2wp.php 的那一层）
	$src_dir = '';
	$stack   = array( $extract_dir );
	while ( $stack ) {
		$cur = array_pop( $stack );
		if ( file_exists( rtrim( $cur, '/\\' ) . '/huluxia2wp.php' ) ) {
			$src_dir = $cur;
			break;
		}
		foreach ( (array) glob( rtrim( $cur, '/\\' ) . '/*', GLOB_ONLYDIR ) as $sub ) {
			$stack[] = $sub;
		}
	}

	if ( '' === $src_dir ) {
		hlx_remove_dir( $extract_dir );
		return array( 'ok' => false, 'message' => '更新包结构异常（未找到 huluxia2wp.php）' );
	}

	// 6) 逐文件替换（只覆盖插件目录内的文件）
	$replaced = hlx_copy_dir( $src_dir, HLX_PATH );
	hlx_remove_dir( $extract_dir );

	if ( $replaced < 1 ) {
		return array( 'ok' => false, 'message' => '文件替换失败（检查插件目录写入权限），原版本未受影响' );
	}

	hlx_log( sprintf( '✅ 更新完成：替换 %d 个文件（原版本 %s 已备份到 %s）', $replaced, HLX_VERSION, $backup ) );

	return array(
		'ok'      => true,
		'message' => sprintf( '更新完成，已替换 %d 个文件。原版本已备份到 %s', $replaced, $backup ),
	);
}

/**
 * AJAX：检查更新
 */
function hlx_ajax_check_update(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => '无权限' ), 403 );
	}
	check_ajax_referer( 'hlx_autosave', 'nonce' );

	wp_send_json_success( array( 'update' => hlx_check_update() ) );
}
add_action( 'wp_ajax_hlx_check_update', 'hlx_ajax_check_update' );

/**
 * AJAX：执行更新
 */
function hlx_ajax_do_update(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => '无权限' ), 403 );
	}
	check_ajax_referer( 'hlx_autosave', 'nonce' );

	$url    = isset( $_POST['url'] ) ? esc_url_raw( wp_unslash( $_POST['url'] ) ) : '';
	$sha256 = isset( $_POST['sha256'] ) ? strtolower( trim( sanitize_text_field( wp_unslash( $_POST['sha256'] ) ) ) ) : '';

	try {
		$result = hlx_do_update( $url, $sha256 );
	} catch ( Throwable $e ) {
		$result = array( 'ok' => false, 'message' => '更新过程出错：' . $e->getMessage() . '（原版本未受影响）' );
	}

	if ( $result['ok'] ) {
		wp_send_json_success( array( 'message' => $result['message'] ) );
	}
	wp_send_json_error( array( 'message' => $result['message'] ) );
}
add_action( 'wp_ajax_hlx_do_update', 'hlx_ajax_do_update' );

/**
 * 采集统计。
 *
 * @return array 统计数据
 */
function hlx_collect_stats(): array {
	global $wpdb;

	$stats = array(
		'total'    => 0,
		'today'    => 0,
		'week'     => 0,
		'month'    => 0,
		'days'     => array(),
		'cats'     => array(),
		'no_image' => 0,
		'no_pay'   => 0,
	);

	// 采集文章总数
	try {
		$stats['total'] = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT pm.post_id) FROM {$wpdb->postmeta} pm
				 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
				 WHERE pm.meta_key = %s AND p.post_status NOT IN ('trash','auto-draft')",
				'_hlx_post_id'
			)
		);
	} catch ( Throwable $e ) {
		$stats['total'] = 0;
	}

	// 取最近 600 篇采集文章做时间分布与分类统计
	$ids = get_posts(
		array(
			'post_type'      => 'post',
			'post_status'    => 'any',
			'posts_per_page' => 600,
			'fields'         => 'ids',
			'no_found_rows'  => true,
			'meta_key'       => '_hlx_post_id', // phpcs:ignore WordPress.DB.SlowDBQuery
			'orderby'        => 'date',
			'order'          => 'DESC',
		)
	);

	$today = current_time( 'Y-m-d' );
	$week  = gmdate( 'Y-m-d', strtotime( '-6 days' ) );
	$month = gmdate( 'Y-m-d', strtotime( '-29 days' ) );

	// 最近 7 天柱状图
	for ( $i = 6; $i >= 0; $i-- ) {
		$day             = gmdate( 'Y-m-d', strtotime( "-{$i} days" ) );
		$stats['days'][ $day ] = 0;
	}

	foreach ( (array) $ids as $pid ) {
		$pid = (int) $pid;
		$ts  = (int) get_post_field( 'post_date_gmt', $pid );
		if ( ! $ts ) {
			continue;
		}
		$day = gmdate( 'Y-m-d', $ts );

		if ( $day === $today ) {
			$stats['today']++;
		}
		if ( $day >= $week ) {
			$stats['week']++;
		}
		if ( $day >= $month ) {
			$stats['month']++;
		}
		if ( isset( $stats['days'][ $day ] ) ) {
			$stats['days'][ $day ]++;
		}

		// 分类分布
		$terms = wp_get_post_terms( $pid, 'category', array( 'fields' => 'names' ) );
		if ( ! is_wp_error( $terms ) && $terms ) {
			$cat = (string) $terms[0];
			if ( ! isset( $stats['cats'][ $cat ] ) ) {
				$stats['cats'][ $cat ] = 0;
			}
			$stats['cats'][ $cat ]++;
		}

		// 缺特色图 / 缺付费配置
		if ( ! get_post_thumbnail_id( $pid ) ) {
			$stats['no_image']++;
		}
		if ( ! get_post_meta( $pid, hlx_zibll_pay_meta_key(), true ) ) {
			$stats['no_pay']++;
		}
	}

	arsort( $stats['cats'] );
	$stats['cats'] = array_slice( $stats['cats'], 0, 8, true );

	return $stats;
}

/**
 * AJAX：启动采集任务（立即返回，后台执行）
 */
function hlx_ajax_start_task(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => '无权限' ), 403 );
	}
	check_ajax_referer( 'hlx_autosave', 'nonce' );

	$type   = isset( $_POST['task_type'] ) ? sanitize_key( $_POST['task_type'] ) : 'auto';
	$params = array();

	if ( 'manual' === $type ) {
		$items = isset( $_POST['items'] ) ? json_decode( wp_unslash( $_POST['items'] ), true ) : array();
		if ( ! is_array( $items ) || ! $items ) {
			wp_send_json_error( array( 'message' => '没有勾选任何帖子' ) );
		}
		$params['items'] = array_slice( $items, 0, 50 );
	} else {
		$params['count'] = isset( $_POST['count'] ) ? absint( $_POST['count'] ) : 0;
	}

	// 已有任务在跑 → 返回现有任务，不重复启动
	$state = hlx_task_state();
	if ( in_array( (string) ( $state['status'] ?? '' ), array( 'queued', 'running' ), true )
		&& ( time() - (int) ( $state['heartbeat'] ?? 0 ) ) < 300 ) {
		wp_send_json_success( array( 'task' => $state['id'], 'resumed' => true, 'message' => '已有任务在运行中' ) );
	}

	$task = hlx_task_create( $type, $params );
	$id   = (string) $task['id'];

	// 首选：先把响应发给浏览器，再在当前进程继续执行
	if ( function_exists( 'fastcgi_finish_request' ) && ! headers_sent() && ! wp_doing_cron() ) {
		while ( ob_get_level() > 0 ) {
			@ob_end_clean();
		}
		header( 'Content-Type: application/json; charset=utf-8' );
		echo wp_json_encode( array( 'success' => true, 'data' => array( 'task' => $id, 'message' => '任务已在后台启动' ) ) );
		fastcgi_finish_request();
		hlx_task_process( $id );
		exit;
	}

	// 兜底：非阻塞请求 + Cron
	hlx_task_dispatch( $id );
	wp_send_json_success( array( 'task' => $id, 'message' => '任务已在后台启动' ) );
}
add_action( 'wp_ajax_hlx_start_task', 'hlx_ajax_start_task' );

/**
 * AJAX：更新已发布文章
 */
function hlx_ajax_update_post(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => '无权限' ), 403 );
	}
	check_ajax_referer( 'hlx_autosave', 'nonce' );

	$article_id = isset( $_POST['article_id'] ) ? absint( $_POST['article_id'] ) : 0;
	if ( ! $article_id ) {
		wp_send_json_error( array( 'message' => '参数错误' ) );
	}

	$result = hlx_update_published_post( $article_id );
	if ( $result['ok'] ) {
		wp_send_json_success( array( 'message' => $result['msg'] ) );
	}
	wp_send_json_error( array( 'message' => $result['msg'] ) );
}
add_action( 'wp_ajax_hlx_update_post', 'hlx_ajax_update_post' );

/**
 * AJAX：批量管理已采集文章
 *
 * action: move（改分类） / delete（删除） / republish（重新发布）
 */
function hlx_ajax_batch_posts(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => '无权限' ), 403 );
	}
	check_ajax_referer( 'hlx_autosave', 'nonce' );

	$op   = isset( $_POST['op'] ) ? sanitize_key( $_POST['op'] ) : '';
	$ids  = isset( $_POST['ids'] ) ? json_decode( wp_unslash( $_POST['ids'] ), true ) : array();
	$ids  = is_array( $ids ) ? array_slice( array_map( 'absint', $ids ), 0, 100 ) : array();
	if ( ! $ids ) {
		wp_send_json_error( array( 'message' => '没有选择文章' ) );
	}

	$ok_n    = 0;
	$fail_n  = 0;
	$msgs    = array();

	switch ( $op ) {
		case 'move':
			$cat = isset( $_POST['category'] ) ? absint( $_POST['category'] ) : 0;
			if ( ! $cat ) {
				wp_send_json_error( array( 'message' => '请选择目标分类' ) );
			}
			foreach ( $ids as $aid ) {
				if ( wp_set_post_categories( $aid, array( $cat ) ) ) {
					$ok_n++;
				} else {
					$fail_n++;
				}
			}
			$msgs[] = '已移动 ' . $ok_n . ' 篇';
			break;

		case 'delete':
			if ( ! current_user_can( 'delete_posts' ) ) {
				wp_send_json_error( array( 'message' => '无删除权限' ) );
			}
			foreach ( $ids as $aid ) {
				// 只有采集文章才允许批量删（避免误删手动文章）
				if ( ! get_post_meta( $aid, '_hlx_post_id', true ) ) {
					$fail_n++;
					continue;
				}
				wp_delete_post( $aid, true );
				$ok_n++;
			}
			$msgs[] = '已删除 ' . $ok_n . ' 篇';
			break;

		case 'republish':
			$changed_n = 0;
			foreach ( $ids as $aid ) {
				$result = hlx_update_published_post( $aid );
				if ( ! empty( $result['changed'] ) ) {
					$ok_n++;
					$changed_n++;
				} elseif ( ! empty( $result['ok'] ) ) {
					// 原帖无变化，跳过不写入
				} else {
					$fail_n++;
					$msgs[] = $result['msg'];
				}
			}
			$msgs[] = sprintf( '检查 %d 篇：更新 %d，无变化 %d', $ok_n + $fail_n, $changed_n, $ok_n + $fail_n - $changed_n );
			break;

		case 'check':
			$changed = array();
			foreach ( $ids as $aid ) {
				$origin = (int) get_post_meta( $aid, '_hlx_post_id', true );
				if ( ! $origin ) {
					continue;
				}
				$detail = hlx_post_detail( $origin );
				if ( ! $detail ) {
					continue;
				}
				$old_hash = (string) get_post_meta( $aid, '_hlx_content_hash', true );
				$new_hash = md5( (string) $detail['detail'] );
				if ( '' !== $old_hash && $old_hash !== $new_hash ) {
					$changed[] = array( 'id' => $aid, 'title' => get_the_title( $aid ) );
				}
				usleep( 200000 );
			}
			wp_send_json_success( array(
				'changed' => $changed,
				'checked' => count( $ids ),
				'message' => sprintf( '检查 %d 篇，%d 篇原帖有改动', count( $ids ), count( $changed ) ),
			) );

		default:
			wp_send_json_error( array( 'message' => '未知操作' ) );
	}

	wp_send_json_success( array(
		'ok'   => $ok_n,
		'fail' => $fail_n,
		'message' => implode( '，', $msgs ),
	) );
}
add_action( 'wp_ajax_hlx_batch_posts', 'hlx_ajax_batch_posts' );

/**
 * AJAX：采集统计
 */
function hlx_ajax_stats(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => '无权限' ), 403 );
	}
	check_ajax_referer( 'hlx_autosave', 'nonce' );

	wp_send_json_success( array( 'stats' => hlx_collect_stats() ) );
}
add_action( 'wp_ajax_hlx_stats', 'hlx_ajax_stats' );

/**
 * AJAX：清除已完成/已失败的任务状态（不再提示）
 */
function hlx_ajax_task_clear(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => '无权限' ), 403 );
	}
	check_ajax_referer( 'hlx_autosave', 'nonce' );

	$state = hlx_task_state();
	$status = (string) ( $state['status'] ?? '' );
	// 正在跑的任务不允许清除
	if ( in_array( $status, array( 'queued', 'running' ), true ) ) {
		wp_send_json_error( array( 'message' => '任务正在运行，无法清除' ) );
	}

	delete_option( HLX_TASK_OPTION );
	wp_send_json_success( array( 'message' => '已清除' ) );
}
add_action( 'wp_ajax_hlx_task_clear', 'hlx_ajax_task_clear' );

/**
 * AJAX：查询任务状态
 */
function hlx_ajax_task_status(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => '无权限' ), 403 );
	}
	check_ajax_referer( 'hlx_autosave', 'nonce' );

	$state = hlx_task_state();
	unset( $state['params'], $state['token'] );
	wp_send_json_success( array( 'state' => $state ) );
}
add_action( 'wp_ajax_hlx_task_status', 'hlx_ajax_task_status' );

/**
 * AJAX：Worker（服务器自身发起，token 校验）
 */
function hlx_ajax_task_worker(): void {
	$token = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : '';
	$state = hlx_task_state();

	if ( ! $token || empty( $state['token'] ) || ! hash_equals( (string) $state['token'], $token ) ) {
		wp_send_json_error( array( 'message' => 'token 无效' ), 403 );
	}

	$task_id = isset( $_POST['task_id'] ) ? sanitize_text_field( wp_unslash( $_POST['task_id'] ) ) : (string) ( $state['id'] ?? '' );
	hlx_task_process( $task_id );
	wp_send_json_success( array( 'message' => 'done' ) );
}
add_action( 'wp_ajax_hlx_task_worker', 'hlx_ajax_task_worker' );
add_action( 'wp_ajax_nopriv_hlx_task_worker', 'hlx_ajax_task_worker' );


/* ==================================================================
 * 7.7 删除文章时连带删除下载的图片
 * ================================================================== */

/**
 * 删除采集文章时，一并删除它的图片附件。
 *
 * 只处理本插件创建的文章（带 _hlx_post_id meta），
 * 且只删 post_parent 指向该文章的附件，不会误删别的图。
 *
 * @param int          $post_id 文章 ID。
 * @param WP_Post|null $post    文章对象（WP 5.5+ 传入）。
 */
function hlx_delete_attachments_with_post( $post_id, $post = null ): void {
	$post_id = (int) $post_id;
	if ( ! $post_id ) {
		return;
	}

	// 附件自身被删除时也会触发此钩子，跳过
	if ( $post && isset( $post->post_type ) && 'attachment' === $post->post_type ) {
		return;
	}

	// 只处理本插件采集的文章
	$origin = get_post_meta( $post_id, '_hlx_post_id', true );
	if ( empty( $origin ) ) {
		return;
	}

	if ( '1' !== (string) hlx_opt( 'delete_images_with_post', '1' ) ) {
		return;
	}

	require_once ABSPATH . 'wp-admin/includes/post.php';

	$attachments = get_posts(
		array(
			'post_type'      => 'attachment',
			'post_status'    => 'any',
			'post_parent'    => $post_id,
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'no_found_rows'  => true,
		)
	);

	$deleted = 0;
	foreach ( (array) $attachments as $aid ) {
		if ( wp_delete_attachment( (int) $aid, true ) ) {
			$deleted++;
		}
	}

	if ( $deleted ) {
		hlx_log( sprintf( '🗑 删除文章 #%d 及 %d 张图片', $post_id, $deleted ) );
	}
}
add_action( 'before_delete_post', 'hlx_delete_attachments_with_post', 10, 2 );

/**
 * 清理孤儿图片：附件所属文章已不存在，或附件没有任何父文章。
 *
 * @param int $limit 最多清理数量。
 * @return array ['scanned'=>int, 'deleted'=>int]
 */
function hlx_cleanup_orphan_images( int $limit = 200 ): array {
	require_once ABSPATH . 'wp-admin/includes/post.php';

	$attachments = get_posts(
		array(
			'post_type'      => 'attachment',
			'post_status'    => 'any',
			'posts_per_page' => max( 1, min( 500, $limit ) ),
			'fields'         => 'ids',
			'no_found_rows'  => true,
			'meta_query'     => array(
				'relation' => 'OR',
				array(
					'key'     => '_hlx_image',
					'compare' => 'EXISTS',
				),
			),
		)
	);

	$scanned = 0;
	$deleted = 0;
	foreach ( (array) $attachments as $aid ) {
		$aid  = (int) $aid;
		$parent = (int) get_post_field( 'post_parent', $aid );
		$scanned++;

		$orphan = false;
		if ( ! $parent ) {
			$orphan = true; // 没有父文章
		} else {
			$p = get_post( $parent );
			if ( ! $p || 'trash' === $p->post_status || 'auto-draft' === $p->post_status ) {
				$orphan = true;
			}
		}

		if ( $orphan && wp_delete_attachment( $aid, true ) ) {
			$deleted++;
		}
	}

	if ( $deleted ) {
		hlx_log( sprintf( '清理孤儿图片 %d 张（扫描 %d）', $deleted, $scanned ) );
	}

	return array( 'scanned' => $scanned, 'deleted' => $deleted );
}

/**
 * AJAX：重新加载板块列表（下拉加载失败的显式重试入口）。
 */
function hlx_ajax_refresh_categories(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => '无权限' ), 403 );
	}
	check_ajax_referer( 'hlx_autosave', 'nonce' );

	hlx_opt_flush_cache();
	delete_transient( 'hlx_categories_cache' );

	$cats = hlx_categories();
	if ( $cats ) {
		wp_send_json_success( array(
			'cats'    => $cats,
			'message' => sprintf( '板块列表已加载（%d 个）', count( $cats ) ),
		) );
	}

	$backup = get_option( 'hlx_categories_backup', array() );
	if ( is_array( $backup ) && $backup ) {
		wp_send_json_success( array(
			'cats'    => $backup,
			'message' => sprintf( '接口暂不可用，已恢复上次缓存（%d 个板块）', count( $backup ) ),
		) );
	}

	wp_send_json_error( array( 'message' => '葫芦侠接口无法访问，请稍后再试' ) );
}
add_action( 'wp_ajax_hlx_refresh_categories', 'hlx_ajax_refresh_categories' );

/**
 * AJAX：清理孤儿图片
 */
function hlx_ajax_cleanup_images(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => '无权限' ), 403 );
	}
	check_ajax_referer( 'hlx_autosave', 'nonce' );

	$result = hlx_cleanup_orphan_images( 300 );
	wp_send_json_success( array(
		'scanned' => $result['scanned'],
		'deleted' => $result['deleted'],
		'message' => sprintf( '扫描 %d 张，清理 %d 张孤儿图片', $result['scanned'], $result['deleted'] ),
	) );
}
add_action( 'wp_ajax_hlx_cleanup_images', 'hlx_ajax_cleanup_images' );

/* ==================================================================
 * 8. 后台设置页
 * ================================================================== */

/**
 * 注册菜单
 */
function hlx_admin_menu(): void {
	add_menu_page(
		__( '葫芦侠采集', 'huluxia2wp' ),
		__( '葫芦侠采集', 'huluxia2wp' ),
		'manage_options',
		'huluxia2wp',
		'hlx_admin_page',
		'dashicons-download',
		76
	);
}
add_action( 'admin_menu', 'hlx_admin_menu' );

/**
 * 默认设置
 */
function hlx_default_options(): array {
	return array(
		'categories'     => '43',
		'per_run'        => 20,
		'interval_hours' => 6,
		'keywords'       => '',
		'banned'         => '',
		'wp_category'    => 0,
		'post_status'    => 'publish',
		'img_strategy'   => 'site',
		'rw_mode'        => 'local',
		'syn_custom'     => '',
		'ai_url'         => '',
		'ai_key'         => '',
		'ai_model'       => '',
		'ai_prompt'      => '',
		'with_detail'    => '1',
		'rw_title'       => '1',
		'rw_shuffle'     => '1',
		'gutenberg_blocks' => '1',
		'hide_type'      => 'payshow',
		'hide_password'  => '',
		'code_language'  => 'bash',
		'zibll_pay_enabled' => '1',
		'zibll_pay_price'   => '9.9',
		'zibll_vip_free'    => '1',
		'filter_copyright'  => '1',
		'filter_copyright_custom' => '',
		'filter_ads'        => '1',
		'filter_ads_custom' => '',
		'filter_links'      => '1',
		'skip_no_download'  => '1',
		'skip_no_images'    => '0',
		'min_content_length' => '50',
		'footer_note'       => '0',
		'auto_category'      => '1',
		'auto_category_tags' => '0',
		'auto_topics'        => '1',
		'auto_topics_board'  => '1',
		'auto_topics_tags'   => '1',
		'show_app_info'       => '1',
		'show_source_line'    => '0',
		'show_download_label' => '1',
		'filter_junk'         => '1',
		'request_gap_ms'      => '200',
		'img_fast_size'       => '0',
		'log_timing'          => '1',
		'delete_images_with_post' => '1',
		'img_proxy'           => '0',
		'keep_image_posts'    => '1',
		'image_post_min_images'=> '3',
		'image_post_max_text' => '800',
		'image_post_density'  => '0.01',
		'hot_only'            => '0',
		'hot_min_praise'      => '5',
		'hot_min_comments'    => '10',
		'hot_min_hit'         => '500',
		'skip_junk_posts'     => '0',
		'featured_image'      => '1',
		'featured_download'   => '1',
		'auto_excerpt'        => '1',
		'max_pages'           => '10',
		'rw_sentence'         => '1',
		'rw_punctuation'      => '1',
		'rw_intro_outro'      => '0',
		'update_manifest_url' => '',
		'hide_wizard'          => '0',
	);
}

/**
 * 整组设置的清洗回调（Settings API 唯一入口）
 *
 * @param mixed $input 表单提交的原始值。
 * @return array
 */
function hlx_sanitize_options( mixed $input ): array {
	$defaults = hlx_default_options();

	// 非数组提交：保留原设置
	if ( ! is_array( $input ) ) {
		$existing = get_option( HLX_OPTION, array() );
		return is_array( $existing ) && $existing ? $existing : $defaults;
	}

	// 部分更新语义：页签表单只包含本页签的字段。
	// 表单里没有的字段 → 保留数据库现值（不能按默认值重置，否则跨页签保存会互相清空）。
	$old     = get_option( HLX_OPTION, array() );
	if ( ! is_array( $old ) ) {
		$old = array();
	}

	$clean = array();
	foreach ( $defaults as $key => $default_value ) {
		// 该字段不在本次提交里 → 保留现值
		if ( ! array_key_exists( $key, $input ) ) {
			$clean[ $key ] = array_key_exists( $key, $old ) && '' !== $old[ $key ]
				? $old[ $key ]
				: ( 'categories' === $key ? $default_value : $default_value );
			continue;
		}

		$raw = $input[ $key ];

		$clean[ $key ] = match ( $key ) {
			'per_run', 'interval_hours', 'wp_category', 'min_content_length' => absint( $raw ),
			'request_gap_ms'                    => min( 5000, absint( $raw ) ),
			'max_pages'                         => max( 1, min( 100, absint( $raw ) ) ),
			'image_post_min_images'             => max( 1, min( 50, absint( $raw ) ) ),
			'image_post_max_text'               => max( 0, min( 5000, absint( $raw ) ) ),
			'image_post_density'                => max( 0.001, min( 1, (float) $raw ) ),
			'hot_min_praise'                    => max( 0, absint( $raw ) ),
			'hot_min_comments'                  => max( 0, absint( $raw ) ),
			'hot_min_hit'                       => max( 0, absint( $raw ) ),
			'hot_only', 'skip_junk_posts'       => '1' === (string) $raw ? '1' : '0',
			'update_manifest_url'               => esc_url_raw( trim( (string) $raw ) ),
			'zibll_pay_price'                          => (float) $raw,
			'ai_url'                                   => esc_url_raw( (string) $raw ),
			'img_strategy'                             => 'remote' === $raw ? 'remote' : 'site',
			'rw_mode'                                  => in_array( $raw, array( 'off', 'local', 'ai' ), true ) ? $raw : 'local',
			'post_status'                              => 'draft' === $raw ? 'draft' : 'publish',
			'hide_type'                                => in_array( $raw, array( 'none', 'payshow', 'reply', 'logged', 'vip1', 'vip2', 'password' ), true ) ? $raw : 'payshow',
			'code_language'                            => in_array( $raw, array( 'generic', 'bash', 'php', 'javascript', 'python', 'json', 'yaml', 'html', 'sql', 'go', 'java', 'rust' ), true ) ? $raw : 'generic',
			'with_detail', 'rw_title', 'rw_shuffle', 'gutenberg_blocks', 'zibll_pay_enabled', 'zibll_vip_free',
			'filter_copyright', 'filter_ads', 'filter_links', 'skip_no_download', 'skip_no_images', 'footer_note',
			'auto_category', 'auto_category_tags', 'auto_topics', 'auto_topics_board', 'auto_topics_tags',
			'show_app_info', 'show_source_line', 'show_download_label', 'filter_junk',
			'img_fast_size', 'log_timing', 'delete_images_with_post', 'img_proxy',
			'featured_image', 'featured_download', 'auto_excerpt',
			'keep_image_posts' => '1' === (string) $raw ? '1' : '0',
			default                                    => sanitize_text_field( (string) $raw ),
		};
	}

	// 板块列表：多选 select 提交为数组，转为逗号分隔字符串
	$cats_raw = $input['categories'] ?? null;
	if ( null !== $cats_raw ) {
		if ( is_array( $cats_raw ) ) {
			$cats_raw = implode( ',', array_map( 'absint', $cats_raw ) );
		}
		$clean['categories'] = sanitize_text_field( (string) $cats_raw );
	} elseif ( isset( $old['categories'] ) && '' !== $old['categories'] ) {
		$clean['categories'] = $old['categories'];
	}

	return $clean;
}

/**
 * AJAX 帖子列表（手动筛选用）
 */
function hlx_ajax_list_posts(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => '无权限' ), 403 );
	}
	check_ajax_referer( 'hlx_autosave', 'nonce' );

	$cat  = isset( $_POST['cat'] ) ? absint( $_POST['cat'] ) : 43;
	$page = isset( $_POST['page'] ) ? max( 1, absint( $_POST['page'] ) ) : 1;
	$sort = isset( $_POST['sort'] ) ? absint( $_POST['sort'] ) : 0;

	$start = ( $page - 1 ) * 20;
	$posts = hlx_post_list( $cat, $start, 20 );
	if ( ! $posts ) {
		wp_send_json_error( array( 'message' => '该板块没有取到帖子' ) );
	}

	$items = array();
	foreach ( $posts as $p ) {
		$pid = (int) ( $p['postID'] ?? 0 );
		if ( ! $pid ) {
			continue;
		}
		$items[] = array(
			'id'      => $pid,
			'title'   => isset( $p['title'] ) ? $p['title'] : '',
			'time'    => ! empty( $p['createTime'] ) ? date_i18n( 'm-d H:i', (int) ( $p['createTime'] / 1000 ) ) : '',
			'reply'   => isset( $p['commentCount'] ) ? (int) $p['commentCount'] : 0,
			'praise'  => isset( $p['praise'] ) ? (int) $p['praise'] : 0,
			'isApp'   => ! empty( $p['isAppPost'] ) ? 1 : 0,
			'quoted'  => hlx_post_exists( $pid ),
			// appUrl 等字段只在列表接口里存在，详情接口没有 —— 前端选中后原样回传
			'appUrl'      => isset( $p['appUrl'] ) ? $p['appUrl'] : '',
			'appName'     => isset( $p['appName'] ) ? $p['appName'] : '',
			'appVersion'  => isset( $p['appVersion'] ) ? $p['appVersion'] : '',
			'appSize'     => isset( $p['appSize'] ) ? $p['appSize'] : '',
			'appIntroduce'=> isset( $p['appIntroduce'] ) ? $p['appIntroduce'] : '',
			'images'      => isset( $p['images'] ) && is_array( $p['images'] ) ? array_slice( $p['images'], 0, 9 ) : array(),
		);
	}

	wp_send_json_success( array(
		'items'  => $items,
		'page'   => $page,
		'start'  => isset( $j['start'] ) ? 0 : ( $start + 20 ),
		'hasMore' => count( $items ) >= 20,
	) );
}
add_action( 'wp_ajax_hlx_list_posts', 'hlx_ajax_list_posts' );

/**
 * AJAX 采集选中的帖子
 */
/**
 * 手动采集选中的帖子（AJAX 与后台任务共用）。
 *
 * @param array $items 列表项（含 id/appUrl/images 等）。
 * @return array ok/dup/skip
 */
function hlx_collect_items( array $items ): array {
	$items = array_slice( $items, 0, 50 );

	if ( function_exists( 'set_time_limit' ) ) {
		@set_time_limit( 0 );
	}

	$ok_n    = 0;
	$dup_n   = 0;
	$skip_n  = 0;
	$scanned = 0;

	foreach ( $items as $item ) {
		if ( ! is_array( $item ) ) {
			continue;
		}
		$pid = absint( $item['id'] ?? 0 );
		if ( ! $pid ) {
			continue;
		}

		$detail = hlx_post_detail( $pid );
		if ( ! $detail ) {
			$skip_n++;
			continue;
		}
		$detail['postID']      = $pid;
		$detail['need_detail'] = false;

		foreach ( array( 'appUrl', 'appName', 'appVersion', 'appSize', 'appIntroduce', 'images' ) as $field ) {
			if ( ! empty( $item[ $field ] ) && empty( $detail[ $field ] ) ) {
				$detail[ $field ] = $item[ $field ];
			}
		}

		$detail['catTitle'] = '';
		if ( ! empty( $detail['category']['title'] ) ) {
			$detail['catTitle'] = $detail['category']['title'];
		}

		$result = hlx_publish_post( $detail );
		$scanned++;
		do_action( 'hlx_crawl_progress', array(
			'scanned'   => $scanned,
			'published' => $ok_n + ( $result ? 1 : 0 ),
			'title'     => $detail['title'] ?? '',
			'ok'        => (bool) $result,
		) );

		if ( $result ) {
			$ok_n++;
			hlx_log( sprintf( '✓ 手动发布 %s', $detail['title'] ?? '' ) );
		} elseif ( hlx_post_exists( $pid ) ) {
			$dup_n++;
		} else {
			$skip_n++;
		}
		usleep( 300000 );
	}

	return array( 'ok' => $ok_n, 'dup' => $dup_n, 'skip' => $skip_n );
}

function hlx_ajax_collect_selected(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => '无权限' ), 403 );
	}
	check_ajax_referer( 'hlx_autosave', 'nonce' );

	$items = isset( $_POST['items'] ) ? json_decode( wp_unslash( $_POST['items'] ), true ) : array();
	// 兼容旧版只传 id 数组
	if ( ! is_array( $items ) || ! $items ) {
		$raw_ids = isset( $_POST['ids'] ) ? json_decode( wp_unslash( $_POST['ids'] ), true ) : array();
		$items   = is_array( $raw_ids ) ? array_map( function ( $i ) { return array( 'id' => $i ); }, $raw_ids ) : array();
	}
	if ( ! $items ) {
		wp_send_json_error( array( 'message' => '没有勾选任何帖子' ) );
	}
	$items = array_slice( $items, 0, 50 );

	if ( function_exists( 'set_time_limit' ) ) {
		@set_time_limit( 0 );
	}

	$ok_n   = 0;
	$dup_n  = 0;
	$skip_n = 0;
	$titles = array();

	foreach ( $items as $item ) {
		if ( ! is_array( $item ) ) {
			continue;
		}
		$pid = absint( $item['id'] ?? 0 );
		if ( ! $pid ) {
			continue;
		}

		$detail = hlx_post_detail( $pid );
		if ( ! $detail ) {
			$skip_n++;
			continue;
		}
		$detail['postID']      = $pid;
		$detail['need_detail'] = false; // 详情已拿到

		// 关键：列表接口才有的字段（appUrl 等）从这里合并，详情接口没有
		foreach ( array( 'appUrl', 'appName', 'appVersion', 'appSize', 'appIntroduce', 'images' ) as $field ) {
			if ( ! empty( $item[ $field ] ) && empty( $detail[ $field ] ) ) {
				$detail[ $field ] = $item[ $field ];
			}
		}

		$detail['catTitle'] = '';
		if ( ! empty( $detail['category']['title'] ) ) {
			$detail['catTitle'] = $detail['category']['title'];
		}

		// 不在此时预判跳过：appUrl 可能来自正文网盘链接，由 hlx_publish_post 内部先提取再判断
		$result = hlx_publish_post( $detail );
		if ( $result ) {
			$ok_n++;
			$titles[] = $detail['title'] ?? '';
			hlx_log( sprintf( '✓ 手动发布 %s', $detail['title'] ?? '' ) );
		} elseif ( hlx_post_exists( $pid ) ) {
			$dup_n++;
		} else {
			$skip_n++;
		}
		usleep( 300000 );
	}

	wp_send_json_success( array(
		'ok'   => $ok_n,
		'dup'  => $dup_n,
		'skip' => $skip_n,
		'titles' => $titles,
	) );
}
add_action( 'wp_ajax_hlx_collect_selected', 'hlx_ajax_collect_selected' );

/**
 * AJAX 环境诊断：把子比/文章的关键事实全部查出来
 */
function hlx_ajax_diagnostics(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => '无权限' ), 403 );
	}
	check_ajax_referer( 'hlx_diagnostics', 'nonce' );

	// download_url() 在 wp-admin/includes/file.php，admin-ajax 默认不加载
	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/media.php';

	// 任何一项检测抛异常都不影响整体返回
	$GLOBALS['hlx_diag_checks'] = array();
	try {
		hlx_diagnostics_collect();
	} catch ( Throwable $e ) {
		$GLOBALS['hlx_diag_checks'][] = array(
			'label'  => '诊断异常',
			'ok'     => false,
			'detail' => $e->getMessage() . ' @ ' . basename( $e->getFile() ) . ':' . $e->getLine(),
		);
	}

	wp_send_json_success( array( 'checks' => $GLOBALS['hlx_diag_checks'] ) );
}

/**
 * 收集诊断项（结果写入 $GLOBALS['hlx_diag_checks']）。
 */
function hlx_diagnostics_collect(): void {
	$checks =& $GLOBALS['hlx_diag_checks'];
	$checks = array();

	// 1. 主题
	$theme = wp_get_theme();
	$checks[] = array( 'label' => '当前主题', 'ok' => true,
		'detail' => $theme->get( 'Name' ) . '（模板目录: ' . $theme->get_template() . '）' );

	// 2. 子比特征函数
	$fns = array( '_pz', 'zibpay_is_paid', 'zib_get_option', 'zib_update_post_meta' );
	foreach ( $fns as $fn ) {
		$checks[] = array( 'label' => "函数 {$fn}", 'ok' => function_exists( $fn ),
			'detail' => function_exists( $fn ) ? '存在' : '不存在' );
	}

	// 3. 隐藏内容短代码是否注册
	$checks[] = array( 'label' => '短代码 [hidecontent]', 'ok' => shortcode_exists( 'hidecontent' ),
		'detail' => shortcode_exists( 'hidecontent' ) ? '已注册（服务端可渲染）' : '未注册！当前主题不支持隐藏内容功能' );

	// 4. Gutenberg 扩展开关
	$closed = function_exists( '_pz' ) ? _pz( 'close_gutenberg' ) : null;
	$checks[] = array( 'label' => '主题古腾堡扩展', 'ok' => empty( $closed ),
		'detail' => $closed ? '已关闭（主题设置里 close_gutenberg 开启，自定义块不生效）' : '正常' );

	// 5. 最近一篇采集文章的实际内容结构
	$recent = get_posts( array(
		'post_type' => 'post', 'post_status' => 'any', 'posts_per_page' => 1,
		'meta_key' => '_hlx_post_id', 'fields' => 'ids',
	) );
	if ( $recent ) {
		$pid    = (int) $recent[0];
		$content = (string) get_post( $pid )->post_content;
		$checks[] = array( 'label' => "最近采集文章 #{$pid}", 'ok' => true,
			'detail' => '长度 ' . strlen( $content ) . ' 字节，是区块内容: ' . ( str_contains( $content, '<!-- wp:' ) ? '是' : '否（纯 HTML）' ) );

		// 各块统计
		$block_names = array();
		if ( preg_match_all( '/<!-- wp:([a-z0-9\/-]+)/i', $content, $mm ) ) {
			$block_names = array_count_values( $mm[1] );
		}
		$want = array( 'paragraph', 'image', 'gallery', 'zibllblock/hide-content', 'zibllblock/enlighter', 'shortcode', 'buttons', 'heading', 'code', 'html' );
		foreach ( $want as $block ) {
			$n = $block_names[ $block ] ?? 0;
			$checks[] = array( 'label' => "　块 {$block}", 'ok' => $n > 0, 'detail' => "出现 {$n} 次" );
		}

		// 图片入库实测
		$img_count = 0;
		if ( preg_match_all( '/https?:\/\/[^\s"\'<>]+\.(?:jpg|jpeg|png|gif|webp)/i', $content, $im ) ) {
			$img_count = count( array_unique( $im[0] ) );
		}
		if ( $img_count ) {
			$test_url = array_values( array_unique( $im[0] ) )[0];
			$tmp      = download_url( $test_url, 15 );
			if ( is_wp_error( $tmp ) ) {
				$checks[] = array( 'label' => '　图片下载实测', 'ok' => false,
					'detail' => '失败：' . $tmp->get_error_message() . ' ← 服务器无法下载葫芦侠图床' );
			} else {
				$size = filesize( $tmp );
				$ok   = $size > 1000;
				$checks[] = array( 'label' => '　图片下载实测', 'ok' => $ok,
					'detail' => sprintf( '成功：%s（%d KB）%s', basename( $test_url ), (int) ( $size / 1024 ),
						$ok ? '' : ' ← 文件过小，可能被防盗链返回错误页' ) );
				@unlink( $tmp );
			}
			$checks[] = array( 'label' => '　文章内图片数', 'ok' => $img_count > 0, 'detail' => $img_count . ' 张' );
		} else {
			$checks[] = array( 'label' => '　文章内图片数', 'ok' => false, 'detail' => '该文章没有图片' );
		}

		// 付费 meta
		$pay = get_post_meta( $pid, 'posts_zibpay', true );
		$checks[] = array( 'label' => '　posts_zibpay 付费 meta', 'ok' => ! empty( $pay ),
			'detail' => $pay ? json_encode( $pay, JSON_UNESCAPED_UNICODE ) : '未写入（付费属性未开启或子比检测失败）' );
		$checks[] = array( 'label' => '　topics 专题', 'ok' => false !== get_the_term_list( $pid, 'topics', '', ',' ),
			'detail' => '见文章页' );
	} else {
		$checks[] = array( 'label' => '最近采集文章', 'ok' => false, 'detail' => '数据库里没有任何采集文章' );
	}
}
add_action( 'wp_ajax_hlx_diagnostics', 'hlx_ajax_diagnostics' );

/**
 * AJAX 立即采集接口
 */
function hlx_ajax_runnow(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => __( '无权限', 'huluxia2wp' ) ), 403 );
	}
	check_ajax_referer( 'hlx_run_now', 'nonce' );

	$count = isset( $_POST['count'] ) ? absint( $_POST['count'] ) : 10;
	$count = $count > 0 ? $count : 10;

	// 采集前先清掉旧日志，让本次结果清晰可见
	update_option( 'hlx_last_log', array(), false );

	if ( function_exists( 'set_time_limit' ) ) {
		@set_time_limit( 0 );
	}

	$n       = hlx_crawl_all( $count );
	$summary = (string) get_option( 'hlx_last_summary', '' );

	wp_send_json_success(
		array(
			'published' => $n,
			'summary'   => $summary,
			'logs'      => array_slice( array_reverse( (array) get_option( 'hlx_last_log', array() ) ), 0, 30 ),
		)
	);
}
add_action( 'wp_ajax_hlx_runnow', 'hlx_ajax_runnow' );

/**
 * AJAX 结构预览接口
 */
function hlx_ajax_preview(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => __( '无权限', 'huluxia2wp' ) ), 403 );
	}
	check_ajax_referer( 'hlx_preview', 'nonce' );

	$cat     = isset( $_POST['cat'] ) ? absint( $_POST['cat'] ) : 43;
	$post_id = isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;

	if ( $post_id ) {
		// 指定帖子：直接拉完整详情
		$detail = hlx_post_detail( $post_id );
		if ( ! $detail ) {
			wp_send_json_error( array( 'message' => '取不到该帖子的详情' ) );
		}
		$sample           = $detail;
		$sample['postID'] = $post_id;
	} else {
		// 未指定：取板块第一篇的详情
		$list = hlx_post_list( $cat, 0, 1 );
		if ( ! $list ) {
			wp_send_json_error( array( 'message' => '该板块没有取到帖子' ) );
		}
		$sample     = $list[0];
		$pid        = (int) $sample['postID'];
		$detail     = hlx_post_detail( $pid );
		if ( $detail ) {
			$sample = $detail;
			$sample['postID'] = $pid;
		}
	}
	$sample['need_detail'] = false;
	// 无正文的帖子（纯图/公告）给提示
	if ( '' === trim( (string) ( $sample['detail'] ?? '' ) ) ) {
		hlx_log( sprintf( '⚠ 预览帖子 %d 没有正文内容', $post_id ?: 0 ) );
	}
	// 合并网盘兜底
	if ( empty( $sample['appUrl'] ) ) {
		$html_raw = wpautop( (string) ( $sample['detail'] ?? '' ) );
		$u = hlx_extract_download_url( $html_raw );
		if ( $u ) {
			$sample['appUrl'] = $u;
		}
	}

	$markup = hlx_build_preview( $sample );

	// 用前台完整渲染管线（do_blocks → 短代码 → 主题过滤器），
	// 与访客看到的文章页效果一致，而不是只跑一次 do_shortcode
	$rendered = apply_filters( 'the_content', $markup );

	// 说明：付费/回复等隐藏模式在预览里以「未验证身份」的方式渲染，
	// 子比对 payshow 会因为文章不在数据库而直接放行 —— 真实文章中会显示付费框。
	wp_send_json_success(
		array(
			'markup'   => $markup,
			'rendered' => $rendered,
			'title'    => isset( $sample['title'] ) ? $sample['title'] : '',
			'hint'     => __( '提示：预览环境没有登录态与订单数据，付费/回复模式会直接显示内容；真实文章中会按子比规则隐藏。', 'huluxia2wp' ),
		)
	);
}
add_action( 'wp_ajax_hlx_preview', 'hlx_ajax_preview' );

/**
 * AJAX 自动保存接口（绕开 options.php，避免 404 / 重定向问题）
 */
function hlx_ajax_autosave(): void {
	// 支持通用 patch：{"键":"值"}
	if ( isset( $_POST['patch'] ) ) {
		$patch = json_decode( wp_unslash( $_POST['patch'] ), true );
		if ( is_array( $patch ) ) {
			$allowed = array( 'hide_wizard' );
			foreach ( $patch as $k => $v ) {
				if ( in_array( $k, $allowed, true ) ) {
					hlx_opt_set( $k, sanitize_text_field( (string) $v ) );
				}
			}
			wp_send_json_success( array( 'message' => 'ok' ) );
		}
	}

	// 检查权限 + nonce
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => __( '无权限', 'huluxia2wp' ) ), 403 );
	}
	check_ajax_referer( 'hlx_autosave', 'nonce' );

	// 未提交设置数据
	if ( ! isset( $_POST['hlx_options'] ) || ! is_array( $_POST['hlx_options'] ) ) {
		wp_send_json_error( array( 'message' => __( '没有设置数据', 'huluxia2wp' ) ), 400 );
	}

	// options.php 会做 wp_unslash，这里手动做（ajax 直连没有这一步）
	$input = wp_unslash( $_POST['hlx_options'] );

	$old   = get_option( HLX_OPTION, array() );
	$clean = hlx_sanitize_options( $input );

	// 关键键保护：跨表单保存时 categories 不在当前表单中，保留原值
	if ( ! array_key_exists( 'categories', is_array( $input ) ? $input : array() ) ) {
		$clean['categories'] = is_array( $old ) ? ( $old['categories'] ?? '43' ) : '43';
	}

	update_option( HLX_OPTION, $clean );
	hlx_opt_flush_cache();
	hlx_reschedule_event();
	hlx_log( '设置已自动保存（AJAX）' );

	wp_send_json_success( array( 'message' => __( '已保存', 'huluxia2wp' ) ) );
}
add_action( 'wp_ajax_hlx_autosave', 'hlx_ajax_autosave' );

/**
 * 注册设置项（单个数组型 option，由 Settings API 统一管理）
 */
function hlx_register_settings(): void {
	register_setting(
		'hlx_settings',
		HLX_OPTION,
		array(
			'type'              => 'array',
			'sanitize_callback' => 'hlx_sanitize_options',
			'default'           => hlx_default_options(),
			'show_in_rest'      => false,
		)
	);
}
add_action( 'admin_init', 'hlx_register_settings' );

/**
 * 保存成功后的处理：重排定时任务 + 记录日志
 */
function hlx_after_save_options( mixed $old_value = null, mixed $value = null ): void {
	hlx_opt_flush_cache();
	hlx_reschedule_event();
	hlx_log( '设置已保存并重新排期' );
}
add_action( 'update_option_' . HLX_OPTION, 'hlx_after_save_options', 10, 2 );
add_action( 'add_option_' . HLX_OPTION, 'hlx_after_save_options', 10, 2 );

/**
 * 旧版本独立 option 迁移到数组型 option
 */
function hlx_maybe_migrate_options(): void {
	$current = get_option( HLX_OPTION, null );
	if ( is_array( $current ) && $current ) {
		return; // 已迁移过
	}

	$legacy = array();
	foreach ( array_keys( hlx_default_options() ) as $key ) {
		$value = get_option( 'hlx_' . $key, null );
		if ( null !== $value && '' !== $value ) {
			$legacy[ $key ] = $value;
		}
	}

	if ( $legacy ) {
		update_option( HLX_OPTION, array_merge( hlx_default_options(), $legacy ) );
	}

	// 清理旧的独立 option，避免 hlx_opt() 的兼容分支读到旧值
	foreach ( array_keys( hlx_default_options() ) as $key ) {
		delete_option( 'hlx_' . $key );
	}
}
add_action( 'admin_init', 'hlx_maybe_migrate_options', 5 );

/**
 * 后台页面
 */
function hlx_admin_page(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( '你没有权限访问此页面。', 'huluxia2wp' ) );
	}

	$notice = '';
	if ( isset( $_GET['settings-updated'] ) && 'true' === $_GET['settings-updated'] ) {
		$notice = 'saved';
	}

	if ( isset( $_POST['hlx_run_now'] ) ) {
		check_admin_referer( 'hlx_run_now' );
		$count  = isset( $_POST['hlx_run_count'] ) ? absint( $_POST['hlx_run_count'] ) : 10;
		$count  = $count > 0 ? $count : 10;
		$n      = hlx_crawl_all( $count );
		$notice = 'ran:' . $n;
	}

	$cats      = hlx_categories();
	$sel       = explode( ',', (string) hlx_opt( 'categories', '43' ) );
	$cats_hint = ''; // 板块列表加载失败时的提示
	$last_logs = get_option( 'hlx_last_log', array() );

	// 当前页签
	$active_tab = isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : 'crawl';
	$tabs       = array(
		'crawl'   => __( '采集设置', 'huluxia2wp' ),
		'manual'  => __( '手动筛选', 'huluxia2wp' ),
		'content' => __( '内容处理', 'huluxia2wp' ),
		'zibll'   => __( '子比适配', 'huluxia2wp' ),
		'stats'   => __( '采集统计', 'huluxia2wp' ),
		'manage'  => __( '文章管理', 'huluxia2wp' ),
		'about'   => __( '关于与更新', 'huluxia2wp' ),
		'logs'    => __( '运行日志', 'huluxia2wp' ),
	);
	if ( ! isset( $tabs[ $active_tab ] ) ) {
		$active_tab = 'crawl';
	}
	?>
	<div class="wrap hlx-wrap">
		<div class="hlx-head">
			<div>
				<h1 class="hlx-title"><?php esc_html_e( '葫芦侠采集发布', 'huluxia2wp' ); ?> <span class="hlx-ver">v<?php echo esc_html( HLX_VERSION ); ?></span></h1>
				<div class="hlx-subtitle">自动采集葫芦侠三楼帖子，按子比主题规范发布</div>
			</div>
		</div>

		<?php if ( 'saved' === $notice ) : ?>
			<div class="notice notice-success is-dismissible hlx-notice"><p><strong>✅</strong> 设置已保存并重新排期。</p></div>
		<?php elseif ( is_string( $notice ) && 0 === strpos( $notice, 'ran:' ) ) : ?>
			<?php $ran = (int) substr( $notice, 4 ); $summary = (string) get_option( 'hlx_last_summary', '' ); ?>
			<div class="notice notice-success is-dismissible hlx-notice">
				<p><strong>✅</strong> 手动采集完成：本次发布 <?php echo $ran; ?> 篇。</p>
				<?php if ( $summary ) : ?>
					<p style="color:#646970;margin-top:0">明细：<?php echo esc_html( $summary ); ?></p>
				<?php endif; ?>
				<?php if ( 0 === $ran ) : ?>
					<p style="color:#d63638;margin-top:0">
						0 篇的常见原因：① 帖子之前已采集过（去重）；② 全部被「跳过规则」命中 —— 到「内容处理」页签检查「无下载链接跳过」「最短正文」；
						③ 标题白名单未命中。明细见「运行日志」页签。
					</p>
				<?php endif; ?>
			</div>
		<?php endif; ?>

		<?php // ── 新手向导：没选板块时显示引导 ── ?>
		<?php if ( hlx_needs_setup() ) : ?>
			<div class="hlx-wizard" id="hlx-wizard">
				<div class="hlx-wizard-head">
					<span class="hlx-wizard-badge">开始使用</span>
					<span>完成下面三步即可开始采集</span>
					<button type="button" class="button button-small" id="hlx-wizard-close" style="margin-left:auto">不再显示</button>
				</div>
				<div class="hlx-wizard-steps">
					<div class="hlx-wizard-step">
						<div class="hlx-wizard-num">1</div>
						<div class="hlx-wizard-body">
							<div class="hlx-wizard-t">选板块</div>
							<div class="hlx-wizard-d">在下面「采集范围」里按住 Ctrl 多选要采集的板块。<br><span class="hlx-hint">新手建议：先只选 1-2 个板块试水</span></div>
						</div>
					</div>
					<div class="hlx-wizard-step">
						<div class="hlx-wizard-num">2</div>
						<div class="hlx-wizard-body">
							<div class="hlx-wizard-t">定发布位置</div>
							<div class="hlx-wizard-d">「发布去向」填 WP 分类 ID（0 = 用默认分类）。<br><span class="hlx-hint">不知道 ID？到「文章 → 分类目录」点任一分类看网址里的 <code>category_ID=xx</code></span></div>
						</div>
					</div>
					<div class="hlx-wizard-step">
						<div class="hlx-wizard-num">3</div>
						<div class="hlx-wizard-body">
							<div class="hlx-wizard-t">开跑</div>
							<div class="hlx-wizard-d">保存设置 → 到底部点「立即采集」。<br><span class="hlx-hint">关页面也能继续跑，回来刷新看进度</span></div>
						</div>
					</div>
				</div>
				<div class="hlx-wizard-links">
					<a href="?post_type=post&page=huluxia2wp&tab=content" class="button button-small">内容处理规则</a>
					<a href="?post_type=post&page=huluxia2wp&tab=zibll" class="button button-small">下载链接隐藏设置</a>
					<a href="?post_type=post&page=huluxia2wp&tab=manage" class="button button-small">已采集文章管理</a>
				</div>
			</div>
		<?php endif; ?>

		<div class="hlx-layout">
		<nav class="hlx-sidenav">
			<?php
			$hlx_tab_icons = array(
				'crawl' => 'download', 'manual' => 'hand', 'content' => 'broom',
				'zibll' => 'palette', 'stats' => 'chart', 'manage' => 'folder',
				'about' => 'info', 'logs' => 'list',
			);
			foreach ( $tabs as $tab_key => $tab_label ) :
				$hlx_label = preg_replace( '/^[^\p{L}\p{N}]+\s*/u', '', $tab_label );
				?>
				<a href="?post_type=post&page=huluxia2wp&tab=<?php echo esc_attr( $tab_key ); ?>"
					data-tab="<?php echo esc_attr( $tab_key ); ?>"
					class="hlx-nav-item <?php echo $active_tab === $tab_key ? 'is-active' : ''; ?>"><?php echo hlx_icon( $hlx_tab_icons[ $tab_key ] ?? 'settings', 16 ); ?><span><?php echo esc_html( $hlx_label ); ?></span></a>
			<?php endforeach; ?>
		</nav>
		<div class="hlx-content">

		<?php // 全局任务 nonce：任何页签都能轮询（不依赖表单存在） ?>
		<input type="hidden" id="hlx-global-task-nonce" value="<?php echo esc_attr( wp_create_nonce( 'hlx_autosave' ) ); ?>">

		<?php // 常驻任务面板：所有页签顶部可见，随时掌握采集进度 ?>
		<div id="hlx-task-global" class="hlx-task-global" style="display:none">
			<div class="hlx-task-head">
				<span class="hlx-task-title">⚙ 采集任务</span>
				<span class="hlx-task-badge" id="hlx-task-badge">运行中</span>
				<span class="hlx-task-hint" id="hlx-task-hint">可以关闭本页面，服务器会继续采集</span>
				<button type="button" class="button button-small" id="hlx-task-refresh" style="margin-left:auto">刷新</button>
				<button type="button" class="button button-small" id="hlx-task-close" style="display:none">清除</button>
			</div>
			<div class="hlx-task-bar"><div class="hlx-task-fill" id="hlx-task-fill"></div></div>
			<div class="hlx-task-info" id="hlx-task-info"></div>
			<details class="hlx-task-details" id="hlx-task-details" open>
				<summary>已发布 / 未发布清单</summary>
				<div class="hlx-task-cols">
					<div class="hlx-task-col hlx-task-ok">
						<div class="hlx-task-col-h" id="hlx-task-ok-h">✓ 已发布 (0)</div>
						<ul id="hlx-task-ok-list"></ul>
					</div>
					<div class="hlx-task-col hlx-task-skip">
						<div class="hlx-task-col-h" id="hlx-task-skip-h">· 跳过 (0)</div>
						<ul id="hlx-task-skip-list"></ul>
					</div>
				</div>
			</details>
		</div>

		<?php if ( true ) : ?>
		<div class="hlx-tab-panel" data-tab="crawl" <?php echo 'crawl' === $active_tab ? '' : 'style="display:none"'; ?>>
		<form method="post" action="options.php" class="hlx-autoform" data-tab="crawl">
			<?php settings_fields( 'hlx_settings' ); ?>
			<input type="hidden" name="hlx_autosave_nonce" value="<?php echo esc_attr( wp_create_nonce( 'hlx_autosave' ) ); ?>">
			<div class="hlx-grid">
				<div class="hlx-card hlx-card-wide">
					<h2 class="hlx-card-title"><?php echo hlx_icon( 'download', 16 ); ?> 采集范围</h2>
					<table class="form-table" role="presentation">
						<tr>
							<th><label for="hlx-categories">采集板块</label></th>
							<td>
								<select id="hlx-categories" name="hlx_options[categories][]" multiple size="10" class="hlx-cat-select">
									<?php if ( $cats ) : ?>
										<?php foreach ( $cats as $cat_id => $cat_title ) : ?>
											<option value="<?php echo esc_attr( $cat_id ); ?>" <?php selected( in_array( (string) $cat_id, $sel, true ) ); ?>>
												<?php echo esc_html( $cat_title ); ?>（ID:<?php echo esc_html( $cat_id ); ?>）
											</option>
										<?php endforeach; ?>
									<?php else : ?>
										<option value="">板块列表加载失败</option>
									<?php endif; ?>
								</select>
								<div class="hlx-load-fail">
									<span>板块列表加载失败，请检查网络后</span>
									<button type="button" class="button button-small hlx-cat-retry">重试加载</button>
								</div>
								<p class="description">按住 Ctrl / ⌘ 可多选板块。</p>
							</td>
						</tr>
						<tr>
							<th><label for="hlx-per-run">每次采集数量</label></th>
							<td>
								<input type="number" id="hlx-per-run" name="hlx_options[per_run]" value="<?php echo esc_attr( hlx_opt( 'per_run', 20 ) ); ?>" min="1" max="200" class="small-text"> 篇 / 板块
							</td>
						</tr>
						<tr>
							<th><label for="hlx-max-pages">翻页深度</label></th>
							<td>
								<input type="number" id="hlx-max-pages" name="hlx_options[max_pages]" value="<?php echo esc_attr( hlx_opt( 'max_pages', 10 ) ); ?>" min="1" max="100" class="small-text"> 页
								<p class="description">每页 20 条。默认 10 页 = 最多扫 200 条；调大可采集更多存量内容（耗时按比例增加）。</p>
							</td>
						</tr>
						<tr>
							<th><label for="hlx-gap">请求间隔</label></th>
							<td>
								<input type="number" id="hlx-gap" name="hlx_options[request_gap_ms]" value="<?php echo esc_attr( hlx_opt( 'request_gap_ms', 200 ) ); ?>" min="0" max="5000" step="50" class="small-text"> 毫秒
								<p class="description">每篇帖子之间的间隔。默认 200ms；设为 0 最快但可能触发接口限流。图片已并发下载，单篇耗时主要在这里和正文处理。</p>
							</td>
						</tr>
					</table>
				</div>

				<div class="hlx-card hlx-card-wide">
					<h2 class="hlx-card-title"><?php echo hlx_icon( 'clock', 16 ); ?> 定时任务</h2>
					<table class="form-table" role="presentation">
						<tr>
							<th><label for="hlx-interval">自动采集间隔</label></th>
							<td>
								每 <input type="number" id="hlx-interval" name="hlx_options[interval_hours]" value="<?php echo esc_attr( hlx_opt( 'interval_hours', 6 ) ); ?>" min="1" max="168" class="small-text"> 小时运行一次
								<p class="description">
									<?php
									$next = wp_next_scheduled( HLX_CRON_HOOK );
									if ( $next ) {
										echo '下次运行：<code>' . esc_html( date_i18n( 'Y-m-d H:i:s', $next ) ) . '</code>';
									} else {
										echo '<span class="hlx-status-badge hlx-status-off">未排期</span><span class="hlx-hint">保存设置后自动创建</span>';
									}
									?>
								</p>
							</td>
						</tr>
					</table>
				</div>

				<div class="hlx-card">
					<h2 class="hlx-card-title"><?php echo hlx_icon( 'folder', 16 ); ?> 发布去向</h2>
					<table class="form-table" role="presentation">
						<tr>
							<th><label for="hlx-category">WP 分类 ID</label></th>
							<td><input type="number" id="hlx-category" name="hlx_options[wp_category]" value="<?php echo esc_attr( hlx_opt( 'wp_category', 0 ) ); ?>" min="0" class="small-text"></td>
						</tr>
						<tr>
							<th>发布状态</th>
							<td>
								<label class="hlx-radio"><input type="radio" name="hlx_options[post_status]" value="publish" <?php checked( 'publish', (string) hlx_opt( 'post_status', 'publish' ) ); ?>> 直接发布</label>
								<label class="hlx-radio"><input type="radio" name="hlx_options[post_status]" value="draft" <?php checked( 'draft', (string) hlx_opt( 'post_status', 'publish' ) ); ?>> 存为草稿</label>
							</td>
						</tr>
					</table>
				</div>

				<div class="hlx-card">
					<h2 class="hlx-card-title"><?php echo hlx_icon( 'search', 16 ); ?> 标题过滤</h2>
					<table class="form-table" role="presentation">
						<tr>
							<th><label for="hlx-keywords">包含关键词</label></th>
							<td><input type="text" id="hlx-keywords" name="hlx_options[keywords]" value="<?php echo esc_attr( hlx_opt( 'keywords', '' ) ); ?>" class="regular-text" placeholder="解锁,会员（留空=全部）"></td>
						</tr>
						<tr>
							<th><label for="hlx-banned">排除关键词</label></th>
							<td><input type="text" id="hlx-banned" name="hlx_options[banned]" value="<?php echo esc_attr( hlx_opt( 'banned', '' ) ); ?>" class="regular-text" placeholder="广告,加群"></td>
						</tr>
					</table>
				</div>
			</div>
			<div class="hlx-autosave-bar"><span class="hlx-autosave-status"></span></div>
		</form>
		</div>
		<?php endif; ?>

		<?php if ( true ) : ?>
		<div class="hlx-tab-panel" data-tab="manual" <?php echo 'manual' === $active_tab ? '' : 'style="display:none"'; ?>>
		<div class="hlx-card hlx-card-wide">
			<h2 class="hlx-card-title"><?php echo hlx_icon( 'hand', 16 ); ?> 手动筛选采集 <span class="hlx-hint">选板块 → 加载帖子 → 勾选 → 采集选中（全部走已配置的内容处理/子比适配规则）</span></h2>
			<div class="hlx-actions-grid" style="margin-bottom:12px">
				<form method="post" action="" class="hlx-action-form" id="hlx-form-list">
					<?php wp_nonce_field( 'hlx_autosave', 'hlx_list_nonce' ); ?>
					<span>板块</span>
					<select id="hlx-list-cat">
						<?php if ( $cats ) : ?>
							<?php foreach ( $cats as $cat_id => $cat_title ) : ?>
								<option value="<?php echo esc_attr( $cat_id ); ?>" <?php selected( 43, (int) $cat_id ); ?>><?php echo esc_html( $cat_title ); ?></option>
							<?php endforeach; ?>
						<?php else : ?>
							<option value="">板块列表加载失败</option>
						<?php endif; ?>
					</select>
					<button type="button" class="button button-small hlx-cat-retry" style="margin-left:6px">重试</button>
					<button type="button" class="button button-small hlx-cat-retry" style="margin-left:6px">重试</button>
					<span>排序</span>
					<select id="hlx-list-sort">
						<option value="0">最新回复</option>
						<option value="1">最新发布</option>
					</select>
					<button type="submit" class="button button-primary" id="hlx-list-btn">📋 加载帖子</button>
					<span class="hlx-run-status"></span>
				</form>
			</div>
			<div id="hlx-list-box" style="display:none">
				<div style="margin-bottom:8px;display:flex;gap:12px;align-items:center">
					<label><input type="checkbox" id="hlx-sel-all"> 全选本页</label>
					<span id="hlx-sel-count" class="description"></span>
					<span style="flex:1"></span>
					<button type="button" class="button button-primary" id="hlx-sel-go">🚀 采集选中的帖子</button>
				</div>
				<div class="hlx-table-scroll">
					<table class="widefat striped" id="hlx-list-table">
						<thead><tr>
							<th style="width:36px"><input type="checkbox" id="hlx-sel-all-head"></th>
							<th style="width:110px">帖子ID</th><th>标题</th>
							<th style="width:60px">回复</th><th style="width:50px">赞</th>
							<th style="width:90px">时间</th><th style="width:70px">状态</th>
						</tr></thead>
						<tbody></tbody>
					</table>
				</div>
				<div style="margin-top:10px;display:flex;gap:10px">
					<button type="button" class="button" id="hlx-list-prev">← 上一页</button>
					<span class="description" id="hlx-list-page" style="align-self:center">第 1 页</span>
					<button type="button" class="button" id="hlx-list-next">下一页 →</button>
				</div>
			</div>
		</div>
		</div>
		<?php endif; ?>

		<?php if ( true ) : ?>
		<div class="hlx-tab-panel" data-tab="content" <?php echo 'content' === $active_tab ? '' : 'style="display:none"'; ?>>
		<form method="post" action="options.php" class="hlx-autoform" data-tab="content">
			<?php settings_fields( 'hlx_settings' ); ?>
			<input type="hidden" name="hlx_autosave_nonce" value="<?php echo esc_attr( wp_create_nonce( 'hlx_autosave' ) ); ?>">
			<div class="hlx-grid">
				<div class="hlx-card hlx-card-wide">
					<h2 class="hlx-card-title"><?php echo hlx_icon( 'broom', 16 ); ?> 内容过滤</h2>
					<table class="form-table" role="presentation">
						<tr>
							<th>版权过滤</th>
							<td>
								<label class="hlx-switch"><input type="hidden" name="hlx_options[filter_copyright]" value="0"><input type="checkbox" name="hlx_options[filter_copyright]" value="1" <?php checked( '1', (string) hlx_opt( 'filter_copyright', '1' ) ); ?>> 自动删除版权声明行</label>
								<p class="description">内置规则：版权声明 / 转载请注明 / 原文地址 / 仅供学习交流 / 侵权联系删除 等。命中即整行删除。</p>
								<textarea name="hlx_options[filter_copyright_custom]" rows="3" class="large-text code" placeholder="每行一条，支持纯文本或 /正则/u 格式"><?php echo esc_textarea( hlx_opt( 'filter_copyright_custom', '' ) ); ?></textarea>
							</td>
						</tr>
						<tr>
							<th>广告过滤</th>
							<td>
								<label class="hlx-switch"><input type="hidden" name="hlx_options[filter_ads]" value="0"><input type="checkbox" name="hlx_options[filter_ads]" value="1" <?php checked( '1', (string) hlx_opt( 'filter_ads', '1' ) ); ?>> 自动删除广告推广行</label>
								<p class="description">内置规则：加微信/QQ群 / 扫码关注 / 兼职刷单 / 网盘会员折扣 / 返利佣金 等。</p>
								<label class="hlx-switch" style="margin-top:6px"><input type="hidden" name="hlx_options[filter_junk]" value="0"><input type="checkbox" name="hlx_options[filter_junk]" value="1" <?php checked( '1', (string) hlx_opt( 'filter_junk', '1' ) ); ?>> <strong>废话过滤</strong>（推荐）—— 模板话术、纯符号行、空洞短句、"拿走吱一声/白嫖"类</label>
								<textarea name="hlx_options[filter_ads_custom]" rows="3" class="large-text code" placeholder="每行一条"><?php echo esc_textarea( hlx_opt( 'filter_ads_custom', '' ) ); ?></textarea>
							</td>
						</tr>
						<tr>
							<th>推广链接</th>
							<td>
								<label class="hlx-switch"><input type="hidden" name="hlx_options[filter_links]" value="0"><input type="checkbox" name="hlx_options[filter_links]" value="1" <?php checked( '1', (string) hlx_opt( 'filter_links', '1' ) ); ?>> 删除网盘推广链接</label>
								<p class="description">正文中指向百度网盘 / 蓝奏云 / 夸克 / 城通等的外链会被移除（避免分流）。</p>
							</td>
						</tr>
					</table>
				</div>

				<div class="hlx-card">
					<h2 class="hlx-card-title"><?php echo hlx_icon( 'x', 16 ); ?> 跳过规则</h2>
					<table class="form-table" role="presentation">
						<tr>
							<th>跳过条件</th>
							<td>
								<label class="hlx-switch"><input type="hidden" name="hlx_options[skip_no_download]" value="0"><input type="checkbox" name="hlx_options[skip_no_download]" value="1" <?php checked( '1', (string) hlx_opt( 'skip_no_download', '1' ) ); ?>> 无下载链接的帖子</label>
							<label class="hlx-switch"><input type="hidden" name="hlx_options[skip_junk_posts]" value="0"><input type="checkbox" name="hlx_options[skip_junk_posts]" value="1" <?php checked( '1', (string) hlx_opt( 'skip_junk_posts', '0' ) ); ?>> <strong>垃圾帖过滤</strong>（求助/灌水/热聊类，不热门就跳过）</label>
							<label class="hlx-switch"><input type="hidden" name="hlx_options[hot_only]" value="0"><input type="checkbox" name="hlx_options[hot_only]" value="1" <?php checked( '1', (string) hlx_opt( 'hot_only', '0' ) ); ?>> <strong>只采集热门帖</strong>（任一指标达标即算热门）</label>
							<p class="description">热门阈值：点赞 ≥ <input type="number" name="hlx_options[hot_min_praise]" value="<?php echo esc_attr( hlx_opt( 'hot_min_praise', 5 ) ); ?>" min="0" class="small-text" style="width:60px;height:26px;padding:2px 6px"> 或 评论 ≥ <input type="number" name="hlx_options[hot_min_comments]" value="<?php echo esc_attr( hlx_opt( 'hot_min_comments', 10 ) ); ?>" min="0" class="small-text" style="width:60px;height:26px;padding:2px 6px"> 或 浏览 ≥ <input type="number" name="hlx_options[hot_min_hit]" value="<?php echo esc_attr( hlx_opt( 'hot_min_hit', 500 ) ); ?>" min="0" class="small-text" style="width:80px;height:26px;padding:2px 6px">。阈值在采集列表阶段就预过滤，省掉无效的详情请求，速度更快。热门帖即使命中垃圾规则也会采集。</p>
								<label class="hlx-switch"><input type="hidden" name="hlx_options[keep_image_posts]" value="0"><input type="checkbox" name="hlx_options[keep_image_posts]" value="1" <?php checked( '1', (string) hlx_opt( 'keep_image_posts', '1' ) ); ?>> <strong>图片资源帖照常采集</strong></label>
								<p class="description">整篇帖子就是图片（壁纸/图集/素材/头像/表情包）时，虽然没有下载链接，但它本身就是资源 —— 开启后自动放行，<strong>不用手动关掉上面的过滤</strong>。判定依据：图片 ≥ <input type="number" name="hlx_options[image_post_min_images]" value="<?php echo esc_attr( hlx_opt( 'image_post_min_images', 3 ) ); ?>" min="1" max="50" class="small-text" style="width:60px;height:26px;padding:2px 6px"> 张，且图片密度 ≥ 每百字 <input type="number" name="hlx_options[image_post_density]" value="<?php echo esc_attr( hlx_opt( 'image_post_density', 0.01 ) ); ?>" min="0.001" max="1" step="0.001" class="small-text" style="width:70px;height:26px;padding:2px 6px"> 张（资讯长文密度极低会自动排除），或标题含资源关键词且正文 ≤ <input type="number" name="hlx_options[image_post_max_text]" value="<?php echo esc_attr( hlx_opt( 'image_post_max_text', 800 ) ); ?>" min="0" max="5000" class="small-text" style="width:70px;height:26px;padding:2px 6px"> 字</p><br>
								<label class="hlx-switch"><input type="hidden" name="hlx_options[skip_no_images]" value="0"><input type="checkbox" name="hlx_options[skip_no_images]" value="1" <?php checked( '1', (string) hlx_opt( 'skip_no_images', '0' ) ); ?>> 无图片的帖子</label>
							</td>
						</tr>
						<tr>
							<th><label for="hlx-minlen">最短正文</label></th>
							<td>
								正文少于 <input type="number" id="hlx-minlen" name="hlx_options[min_content_length]" value="<?php echo esc_attr( hlx_opt( 'min_content_length', 50 ) ); ?>" min="0" class="small-text"> 字时跳过（0 = 不限制）
							</td>
						</tr>
						<tr>
							<th><label for="hlx-withdetail">拉取深度</label></th>
							<td>
								<label class="hlx-switch"><input type="hidden" name="hlx_options[with_detail]" value="0"><input type="checkbox" id="hlx-withdetail" name="hlx_options[with_detail]" value="1" <?php checked( '1', (string) hlx_opt( 'with_detail', '1' ) ); ?>> 拉取帖子全文 + 评论</label>
							</td>
						</tr>
					</table>
				</div>

				<div class="hlx-card">
					<h2 class="hlx-card-title"><?php echo hlx_icon( 'list', 16 ); ?> 伪原创</h2>
					<table class="form-table" role="presentation">
						<tr>
							<th>改写模式</th>
							<td>
								<label class="hlx-radio"><input type="radio" name="hlx_options[rw_mode]" value="off" <?php checked( 'off', (string) hlx_opt( 'rw_mode', 'local' ) ); ?>> 关闭</label>
								<label class="hlx-radio"><input type="radio" name="hlx_options[rw_mode]" value="local" <?php checked( 'local', (string) hlx_opt( 'rw_mode', 'local' ) ); ?>> 本地改写</label>
								<label class="hlx-radio"><input type="radio" name="hlx_options[rw_mode]" value="ai" <?php checked( 'ai', (string) hlx_opt( 'rw_mode', 'local' ) ); ?>> AI 改写</label>
							</td>
						</tr>
						<tr>
							<th>标题 / 段落</th>
							<td>
								<label class="hlx-switch"><input type="hidden" name="hlx_options[rw_title]" value="0"><input type="checkbox" name="hlx_options[rw_title]" value="1" <?php checked( '1', (string) hlx_opt( 'rw_title', '1' ) ); ?>> 标题改写</label>
								<label class="hlx-switch"><input type="hidden" name="hlx_options[rw_shuffle]" value="0"><input type="checkbox" name="hlx_options[rw_shuffle]" value="1" <?php checked( '1', (string) hlx_opt( 'rw_shuffle', '1' ) ); ?>> 段落扰动</label>
							</td>
						</tr>
						<tr>
							<th><label for="hlx-syn">自定义同义词</label></th>
							<td><input type="text" id="hlx-syn" name="hlx_options[syn_custom]" value="<?php echo esc_attr( hlx_opt( 'syn_custom', '' ) ); ?>" class="regular-text" placeholder="原文=替换1|替换2"></td>
						</tr>
					</table>
				</div>

				<div class="hlx-card">
					<h2 class="hlx-card-title"><?php echo hlx_icon( 'settings', 16 ); ?> AI 接口</h2>
					<table class="form-table" role="presentation">
						<tr>
							<th><label for="hlx-ai-url">接口地址</label></th>
							<td><input type="text" id="hlx-ai-url" name="hlx_options[ai_url]" value="<?php echo esc_attr( hlx_opt( 'ai_url', '' ) ); ?>" class="regular-text" placeholder="https://api.deepseek.com/v1/chat/completions"></td>
						</tr>
						<tr>
							<th><label for="hlx-ai-key">API Key</label></th>
							<td><input type="password" id="hlx-ai-key" name="hlx_options[ai_key]" value="<?php echo esc_attr( hlx_opt( 'ai_key', '' ) ); ?>" class="regular-text" autocomplete="off"></td>
						</tr>
						<tr>
							<th><label for="hlx-ai-model">模型</label></th>
							<td><input type="text" id="hlx-ai-model" name="hlx_options[ai_model]" value="<?php echo esc_attr( hlx_opt( 'ai_model', '' ) ); ?>" class="regular-text" placeholder="deepseek-chat"></td>
						</tr>
					</table>
				</div>
			</div>
			<div class="hlx-autosave-bar"><span class="hlx-autosave-status"></span></div>
		</form>
		</div>
		<?php endif; ?>

		<?php if ( true ) : ?>
		<div class="hlx-tab-panel" data-tab="zibll" <?php echo 'zibll' === $active_tab ? '' : 'style="display:none"'; ?>>
		<form method="post" action="options.php" class="hlx-autoform" data-tab="zibll">
			<?php settings_fields( 'hlx_settings' ); ?>
			<input type="hidden" name="hlx_autosave_nonce" value="<?php echo esc_attr( wp_create_nonce( 'hlx_autosave' ) ); ?>">
			<div class="hlx-card hlx-card-wide hlx-diag-card">
				<h2 class="hlx-card-title"><?php echo hlx_icon( 'shield', 16 ); ?> 环境诊断 <span class="hlx-hint">一键检测子比环境与文章实际结构</span></h2>
				<input type="hidden" id="hlx-diag-nonce" value="<?php echo esc_attr( wp_create_nonce( 'hlx_diagnostics' ) ); ?>">
				<button type="button" class="button button-primary" id="hlx-diag-btn">🔍 运行诊断</button>
				<div id="hlx-diag-out" style="display:none;margin-top:12px"></div>
			</div>

			<div class="hlx-grid">
				<div class="hlx-card hlx-card-wide">
					<h2 class="hlx-card-title"><?php echo hlx_icon( 'eye', 16 ); ?> 图片与排版</h2>
					<table class="form-table" role="presentation">
						<tr>
							<th>图片存储</th>
							<td>
								<label class="hlx-radio"><input type="radio" name="hlx_options[img_strategy]" value="site" <?php checked( 'site', (string) hlx_opt( 'img_strategy', 'site' ) ); ?>> 跟随站点上传机制<span class="hlx-hint">本地存本地，配 OSS/COS 自动进桶</span></label>
								<label class="hlx-radio"><input type="radio" name="hlx_options[img_strategy]" value="remote" <?php checked( 'remote', (string) hlx_opt( 'img_strategy', 'site' ) ); ?>> 保持远程外链</label>
							</td>
						</tr>
						<tr>
							<th>删除联动</th>
							<td>
								<label class="hlx-switch"><input type="hidden" name="hlx_options[delete_images_with_post]" value="0"><input type="checkbox" name="hlx_options[delete_images_with_post]" value="1" <?php checked( '1', (string) hlx_opt( 'delete_images_with_post', '1' ) ); ?>> 删除采集文章时，一并删除它的图片</label>
								<p class="description">只删除本插件为该文章下载的图片（附件父级指向该文章），不影响其他文章和手动上传的图。</p>
								<button type="button" class="button button-small" id="hlx-clean-img" style="margin-top:6px">🧹 清理孤儿图片（文章已删但图还在）</button>
								<span id="hlx-clean-img-status" style="margin-left:8px;font-size:12px;color:#8c8f94"></span>
							</td>
						</tr>
						<tr>
							<th>特色图与摘要</th>
							<td>
								<label class="hlx-switch"><input type="hidden" name="hlx_options[featured_image]" value="0"><input type="checkbox" name="hlx_options[featured_image]" value="1" <?php checked( '1', (string) hlx_opt( 'featured_image', '1' ) ); ?>> 设置文章特色图</label>
								<label class="hlx-switch"><input type="hidden" name="hlx_options[featured_download]" value="0"><input type="checkbox" name="hlx_options[featured_download]" value="1" <?php checked( '1', (string) hlx_opt( 'featured_download', '1' ) ); ?>> 远程外链模式也下载首图当特色图</label>
								<label class="hlx-switch"><input type="hidden" name="hlx_options[auto_excerpt]" value="0"><input type="checkbox" name="hlx_options[auto_excerpt]" value="1" <?php checked( '1', (string) hlx_opt( 'auto_excerpt', '1' ) ); ?>> 自动生成文章摘要（SEO description）</label>
								<p class="description">特色图让列表页有封面、利于点击率；摘要取过滤后的正文开头（不含废话），供搜索引擎抓取。</p>
							</td>
						</tr>
						<tr>
							<th>图片防盗链</th>
							<td>
								<label class="hlx-switch"><input type="hidden" name="hlx_options[img_proxy]" value="0"><input type="checkbox" name="hlx_options[img_proxy]" value="1" <?php checked( '1', (string) hlx_opt( 'img_proxy', '0' ) ); ?>> 外链图片走本站代理</label>
								<p class="description">葫芦侠图床有防盗链：浏览器带 Referer 请求会返回 403，图片显示不出来。开启后图片经本站服务器转发（服务端请求不带 Referer），必定显示。缺点是占用服务器带宽。</p>
								<p class="description">不开启也可以：插件已自动给远程图片加 <code>referrerpolicy="no-referrer"</code>，现代浏览器下同样能显示。先试不开，开裂图再开这个。</p>
							</td>
						</tr>
						<tr>
							<th>图片加速</th>
							<td>
								<label class="hlx-switch"><input type="hidden" name="hlx_options[img_fast_size]" value="0"><input type="checkbox" name="hlx_options[img_fast_size]" value="1" <?php checked( '1', (string) hlx_opt( 'img_fast_size', '0' ) ); ?>> 跳过缩略图生成（快很多）</label>
								<p class="description">WordPress 默认会为每张图生成 4-6 种尺寸（0.3-1 秒/张）。开启后只保留原图，入库速度提升明显；文章里的图片仍是原图，显示不受影响。</p>
							</td>
						</tr>
						<tr>
							<th>编辑器排版</th>
							<td>
								<label class="hlx-switch"><input type="hidden" name="hlx_options[gutenberg_blocks]" value="0"><input type="checkbox" name="hlx_options[gutenberg_blocks]" value="1" <?php checked( '1', (string) hlx_opt( 'gutenberg_blocks', '1' ) ); ?>> 输出 Gutenberg 区块（段落/标题/列表/图库逐块可编辑）</label>
							</td>
						</tr>
					</table>
				</div>

				<div class="hlx-card hlx-card-wide">
					<h2 class="hlx-card-title"><?php echo hlx_icon( 'folder', 16 ); ?> 分类与专题自动创建</h2>
					<table class="form-table" role="presentation">
						<tr>
							<th>WP 分类</th>
							<td>
								<label class="hlx-switch"><input type="hidden" name="hlx_options[auto_category]" value="0"><input type="checkbox" name="hlx_options[auto_category]" value="1" <?php checked( '1', (string) hlx_opt( 'auto_category', '1' ) ); ?>> 按葫芦侠板块名自动创建 WP 分类并归类</label>
								<p class="description">例：帖子来自「实用软件」板块 → 自动创建分类「实用软件」并归入。<code>WP 分类 ID</code>（采集设置页）的固定分类同时生效。</p>
							</td>
						</tr>
						<tr>
							<th>标题标签</th>
							<td>
								<label class="hlx-switch"><input type="hidden" name="hlx_options[auto_category_tags]" value="0"><input type="checkbox" name="hlx_options[auto_category_tags]" value="1" <?php checked( '1', (string) hlx_opt( 'auto_category_tags', '0' ) ); ?>> 标题【标签】创建为板块的子分类</label>
								<label class="hlx-switch"><input type="hidden" name="hlx_options[auto_topics_tags]" value="0"><input type="checkbox" name="hlx_options[auto_topics_tags]" value="1" <?php checked( '1', (string) hlx_opt( 'auto_topics_tags', '1' ) ); ?>> 标题【标签】创建为子专题</label>
								<p class="description">关闭子分类时，标题【标签】自动变为普通文章标签。</p>
							</td>
						</tr>
						<tr>
							<th>子比专题</th>
							<td>
								<label class="hlx-switch"><input type="hidden" name="hlx_options[auto_topics]" value="0"><input type="checkbox" name="hlx_options[auto_topics]" value="1" <?php checked( '1', (string) hlx_opt( 'auto_topics', '1' ) ); ?>> 自动创建专题并关联文章</label>
								<label class="hlx-switch"><input type="hidden" name="hlx_options[auto_topics_board]" value="0"><input type="checkbox" name="hlx_options[auto_topics_board]" value="1" <?php checked( '1', (string) hlx_opt( 'auto_topics_board', '1' ) ); ?>> 板块名作为专题</label>
								<p class="description">专题是子比的主题聚合功能（<code>topics</code> 分类法），文章页显示专题入口，专题页聚合同板块内容。</p>
							</td>
						</tr>
					</table>
				</div>

				<div class="hlx-card hlx-card-wide">
					<h2 class="hlx-card-title"><?php echo hlx_icon( 'shield', 16 ); ?> 下载链接隐藏（子比隐藏内容块）</h2>
					<table class="form-table" role="presentation">
						<tr>
							<th><label for="hlx-hide-type">可见模式</label></th>
							<td>
								<select id="hlx-hide-type" name="hlx_options[hide_type]">
									<?php
									$hide_options = array(
										'payshow'  => '🔒 付费阅读可见',
										'reply'    => '💬 评论回复可见',
										'logged'   => '👤 登录后可见',
										'vip1'     => '👑 VIP1 及以上可见',
										'vip2'     => '💎 VIP2 及以上可见',
										'password' => '🔑 输入密码可见',
										'none'     => '不隐藏（直接显示）',
									);
									$cur_hide = (string) hlx_opt( 'hide_type', 'payshow' );
									foreach ( $hide_options as $key => $label ) {
										echo '<option value="' . esc_attr( $key ) . '"' . selected( $cur_hide, $key ) . '>' . esc_html( $label ) . '</option>';
									}
									?>
								</select>
								<p class="description">使用子比原生 <code>zibllblock/hide-content</code> 块包裹下载按钮，权限判断由子比服务端完成。</p>
							</td>
						</tr>
						<tr>
							<th><label for="hlx-hide-password">隐藏密码</label></th>
							<td><input type="text" id="hlx-hide-password" name="hlx_options[hide_password]" value="<?php echo esc_attr( hlx_opt( 'hide_password', '' ) ); ?>" class="regular-text" placeholder="仅密码模式需要"></td>
						</tr>
						<tr>
							<th>下载区内容</th>
							<td>
								<label class="hlx-switch"><input type="hidden" name="hlx_options[show_app_info]" value="0"><input type="checkbox" name="hlx_options[show_app_info]" value="1" <?php checked( '1', (string) hlx_opt( 'show_app_info', '1' ) ); ?>> 资源信息块（名称/版本/大小）</label>
								<label class="hlx-switch"><input type="hidden" name="hlx_options[show_download_label]" value="0"><input type="checkbox" name="hlx_options[show_download_label]" value="1" <?php checked( '1', (string) hlx_opt( 'show_download_label', '1' ) ); ?>> 「下载地址」标签</label>
								<label class="hlx-switch"><input type="hidden" name="hlx_options[show_source_line]" value="0"><input type="checkbox" name="hlx_options[show_source_line]" value="1" <?php checked( '1', (string) hlx_opt( 'show_source_line', '0' ) ); ?>> 「来源：葫芦侠三楼」</label>
								<p class="description">资源信息块只显示接口真实返回的字段；没有版本/大小等信息时整块不输出（不会拿标题充数）。</p>
							</td>
						</tr>
						<tr>
							<th><label for="hlx-code-lang">代码高亮语言</label></th>
							<td>
								<select id="hlx-code-lang" name="hlx_options[code_language]">
									<?php
									$langs    = array(
										'bash'       => 'Bash / Shell',
										'generic'    => '自动识别',
										'php'        => 'PHP',
										'javascript' => 'JavaScript',
										'python'     => 'Python',
										'json'       => 'JSON',
										'yaml'       => 'YAML',
										'html'       => 'HTML',
										'sql'        => 'SQL',
									);
									$cur_lang = (string) hlx_opt( 'code_language', 'bash' );
									foreach ( $langs as $key => $label ) {
										echo '<option value="' . esc_attr( $key ) . '"' . selected( $cur_lang, $key ) . '>' . esc_html( $label ) . '</option>';
									}
									?>
								</select>
								<p class="description">资源信息块（名称/版本/大小）用子比高亮代码块展示，跟随主题 EnlighterJS 主题。</p>
							</td>
						</tr>
					</table>
				</div>

				<div class="hlx-card hlx-card-wide">
					<h2 class="hlx-card-title"><?php echo hlx_icon( 'upload', 16 ); ?> 文章付费属性</h2>
					<table class="form-table" role="presentation">
						<tr>
							<th>付费设置</th>
							<td>
								<label class="hlx-switch"><input type="hidden" name="hlx_options[zibll_pay_enabled]" value="0"><input type="checkbox" name="hlx_options[zibll_pay_enabled]" value="1" <?php checked( '1', (string) hlx_opt( 'zibll_pay_enabled', '1' ) ); ?>> 采集的文章自动设为付费阅读</label>
								<p class="description">写入子比官方 <code>posts_zibpay</code> meta，配合隐藏内容块的「付费阅读可见」才能产生完整的付费效果。</p>
							</td>
						</tr>
						<tr>
							<th><label for="hlx-price">价格</label></th>
							<td>
								<input type="number" name="hlx_options[zibll_pay_price]" value="<?php echo esc_attr( hlx_opt( 'zibll_pay_price', '9.9' ) ); ?>" min="0" step="0.01" class="small-text"> 元　
								<label class="hlx-switch"><input type="hidden" name="hlx_options[zibll_vip_free]" value="0"><input type="checkbox" name="hlx_options[zibll_vip_free]" value="1" <?php checked( '1', (string) hlx_opt( 'zibll_vip_free', '1' ) ); ?>> VIP 免费</label>
							</td>
						</tr>
					</table>
				</div>
			</div>
			<div class="hlx-autosave-bar"><span class="hlx-autosave-status"></span></div>
		</form>
		</div>
		<?php endif; ?>

		<?php if ( true ) : ?>
		<div class="hlx-tab-panel" data-tab="about" <?php echo 'about' === $active_tab ? '' : 'style="display:none"'; ?>>
			<div style="background:#fff;border:1px solid #dce0e6;border-radius:8px;padding:22px 24px;margin-bottom:16px">
				<div style="display:flex;gap:28px;align-items:center;flex-wrap:wrap;padding-bottom:16px;border-bottom:1px solid #e9ecef">
					<div>
						<div style="font-size:12px;color:#646970;margin-bottom:2px">当前版本</div>
						<div id="hlx-cur-ver" style="font-size:30px;font-weight:700;letter-spacing:-.02em;line-height:1.1">v<?php echo esc_html( HLX_VERSION ); ?></div>
					</div>
					<div id="hlx-upd-status" style="flex:1;min-width:220px;border-radius:6px;padding:10px 14px;background:#f1f3f5;border-left:3px solid #a7aaad">
						<div id="hlx-upd-status-title" style="font-size:13px;font-weight:600;color:#1d2327">未检查</div>
						<div id="hlx-upd-status-desc" style="font-size:12px;color:#646970;margin-top:2px;line-height:1.6">点击下方「检查更新」获取最新版本信息</div>
					</div>
				</div>
				<div style="display:flex;align-items:center;gap:10px;margin-top:16px;flex-wrap:wrap">
					<button type="button" class="button" id="hlx-check-update">检查更新</button>
					<button type="button" class="button button-primary" id="hlx-do-update" style="display:none;padding:5px 24px;font-weight:600">立即更新</button>
					<span id="hlx-update-last" style="font-size:12px;color:#a7aaad"></span>
				</div>
				<pre id="hlx-changelog" style="display:none;margin:16px 0 0;padding:12px 16px;background:#f1f3f5;border-radius:6px;font-size:12px;line-height:1.9;color:#50575e;white-space:pre-wrap;word-break:break-word;font-family:inherit"></pre>
			</div>

			<div style="background:#fff;border:1px solid #dce0e6;border-radius:8px;padding:18px 20px;margin-bottom:16px">
				<div style="font-size:14px;font-weight:600;margin-bottom:12px">更新安全机制</div>
				<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:10px;font-size:12px;line-height:1.7">
					<div style="background:#f1f3f5;border-radius:6px;padding:10px 12px"><b style="display:block;margin-bottom:2px">自动备份</b><span style="color:#646970">更新前备份到 uploads/hlx-backups/，保留最近 5 份，可随时还原</span></div>
					<div style="background:#f1f3f5;border-radius:6px;padding:10px 12px"><b style="display:block;margin-bottom:2px">SHA-256 校验</b><span style="color:#646970">文件被篡改或损坏时中止更新</span></div>
					<div style="background:#f1f3f5;border-radius:6px;padding:10px 12px"><b style="display:block;margin-bottom:2px">最小替换</b><span style="color:#646970">只覆盖本插件目录，不触碰其它文件</span></div>
					<div style="background:#f1f3f5;border-radius:6px;padding:10px 12px"><b style="display:block;margin-bottom:2px">出错保护</b><span style="color:#646970">任何异常都会中止并保留原版本</span></div>
				</div>
			</div>

			<div style="background:#fff;border:1px solid #dce0e6;border-radius:8px;padding:18px 20px;margin-bottom:16px">
				<div style="font-size:14px;font-weight:600;margin-bottom:12px">使用说明</div>
				<div style="font-size:12px;line-height:2">
					<div><b style="color:#066fd1">第一次使用</b>　「采集设置」选板块 → 选分类 → 保存 → 点「立即采集」</div>
					<div><b style="color:#066fd1">日常维护</b>　「文章管理」批量分类 / 删除 / 同步原帖；「采集统计」看产量与健康度</div>
					<div><b style="color:#066fd1">进度在哪</b>　采集是后台任务，关页面继续跑；回来刷新看顶部进度条</div>
					<div><b style="color:#066fd1">图片裂图</b>　已自动绕过图床防盗链；仍裂图时在「子比适配」开启图片代理</div>
				</div>
			</div>

			<div style="background:#fff;border:1px solid #dce0e6;border-radius:8px;padding:18px 20px;margin-bottom:16px">
				<details>
					<summary style="cursor:pointer;font-size:13px;font-weight:600;color:#646970">高级设置 · 更新源（默认 GitHub，无需修改）</summary>
					<table class="form-table" role="presentation" style="margin-top:10px">
						<tr>
							<th>更新源地址</th>
							<td>
								<input type="text" id="hlx-update-url" class="regular-text" value="<?php echo esc_attr( hlx_update_manifest_url() ); ?>" placeholder="https://api.github.com/repos/maizll/huluxia2wp/releases/latest">
								<p class="description">默认 GitHub Releases（国内自动回退 jsdelivr CDN）。自建服务器可填公网 JSON 地址，留空恢复默认。</p>
							</td>
						</tr>
					</table>
				</details>
			</div>
		</div>
		<?php endif; ?>

				<?php if ( true ) : ?>
				<div class="hlx-tab-panel" data-tab="manage" <?php echo 'manage' === $active_tab ? '' : 'style="display:none"'; ?>>
			<?php
			// 已采集文章列表
			$hlx_mposts = get_posts(
				array(
					'post_type'      => 'post',
					'post_status'    => 'any',
					'posts_per_page' => 100,
					'no_found_rows'  => true,
					'meta_key'       => '_hlx_post_id', // phpcs:ignore WordPress.DB.SlowDBQuery
					'orderby'        => 'date',
					'order'          => 'DESC',
				)
			);
			?>
			<div class="hlx-card hlx-card-wide">
				<h2 class="hlx-card-title"><?php echo hlx_icon( 'folder', 16 ); ?> 已采集文章（<?php echo count( $hlx_mposts ); ?> 篇，显示最近 100 篇）</h2>

				<?php if ( ! $hlx_mposts ) : ?>
					<p class="hlx-hint">还没有采集过文章，先去「📥 采集设置」跑一轮。</p>
				<?php else : ?>
					<div class="hlx-manage-bar">
						<label class="hlx-switch"><input type="checkbox" id="hlx-mg-all"> 全选</label>
						<span id="hlx-mg-count" class="hlx-hint">已选 0 篇</span>
						<span style="flex:1"></span>
						<span class="hlx-hint">批量移动到分类</span>
						<select id="hlx-mg-cat">
							<option value="">选择分类…</option>
							<?php
							$hlx_cats = get_categories( array( 'hide_empty' => false ) );
							foreach ( $hlx_cats as $hlx_c ) :
								?>
								<option value="<?php echo esc_attr( $hlx_c->term_id ); ?>"><?php echo esc_html( $hlx_c->name ); ?></option>
							<?php endforeach; ?>
						</select>
						<button type="button" class="button" id="hlx-mg-move">移动</button>
						<button type="button" class="button" id="hlx-mg-check">🔍 检查原帖改动</button>
						<button type="button" class="button button-primary" id="hlx-mg-update" style="display:none">同步有更新的（<span id="hlx-mg-chg-n">0</span>）</button>
						<button type="button" class="button hlx-danger" id="hlx-mg-del">删除</button>
					</div>

					<div class="hlx-table-scroll">
						<table class="widefat striped" id="hlx-mg-table">
							<thead>
								<tr>
									<th style="width:36px"><input type="checkbox" id="hlx-mg-all-head"></th>
									<th style="width:110px">来源帖</th>
									<th>标题</th>
									<th style="width:80px">状态</th>
									<th style="width:110px">特色图</th>
									<th style="width:130px">发布时间</th>
									<th style="width:90px">操作</th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( $hlx_mposts as $hlx_mp ) : ?>
									<?php
									$hlx_mid    = (int) get_post_meta( $hlx_mp->ID, '_hlx_post_id', true );
									$hlx_thumb  = get_post_thumbnail_id( $hlx_mp->ID );
									$hlx_pay    = get_post_meta( $hlx_mp->ID, hlx_zibll_pay_meta_key(), true );
									$hlx_have_pay = ! empty( $hlx_pay ) && ( $hlx_pay['pay_type'] ?? 'no' ) !== 'no';
									?>
									<tr data-id="<?php echo esc_attr( $hlx_mp->ID ); ?>">
										<td><input type="checkbox" class="hlx-mg-item" value="<?php echo esc_attr( $hlx_mp->ID ); ?>"></td>
										<td><?php echo esc_html( $hlx_mid ? $hlx_mid : '—' ); ?></td>
										<td><a href="<?php echo esc_url( get_permalink( $hlx_mp->ID ) ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $hlx_mp->post_title ); ?></a></td>
										<td>
											<?php if ( $hlx_mp->post_status === 'publish' ) : ?>
												<span class="badge">已发布</span>
											<?php elseif ( $hlx_mp->post_status === 'draft' ) : ?>
												<span class="badge">草稿</span>
											<?php else : ?>
												<span class="badge"><?php echo esc_html( $hlx_mp->post_status ); ?></span>
											<?php endif; ?>
											<?php if ( $hlx_have_pay ) : ?>
												<span class="badge" style="background:#e7f6e7;color:#007017">已隐藏</span>
											<?php endif; ?>
										</td>
										<td><?php echo $hlx_thumb ? '<span style="color:#00a32a">✓</span>' : '<span style="color:#d63638">✗</span>'; ?></td>
										<td><?php echo esc_html( mysql2date( 'Y-m-d H:i', $hlx_mp->post_date ) ); ?></td>
										<td>
											<button type="button" class="button button-small hlx-mg-one-update" data-id="<?php echo esc_attr( $hlx_mp->ID ); ?>">同步</button>
										</td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
						<div class="hlx-log-pager" id="hlx-log-pager" style="display:none">
							<button type="button" class="button button-small" id="hlx-log-prev">← 上一页</button>
							<span id="hlx-log-page-info" style="margin:0 10px;font-size:12px;color:#646970"></span>
							<button type="button" class="button button-small" id="hlx-log-next">下一页 →</button>
						</div>
					</div>
				</div>
				<?php endif; ?>
			</div>
		<?php endif; ?>

		<?php if ( true ) : ?>
		<div class="hlx-tab-panel" data-tab="stats" <?php echo 'stats' === $active_tab ? '' : 'style="display:none"'; ?>>
			<?php
			$hlx_stats = hlx_collect_stats();
			$hlx_max   = max( 1, max( array_values( $hlx_stats['days'] ) ) );
			?>
			<div class="hlx-card hlx-card-wide">
				<h2 class="hlx-card-title"><?php echo hlx_icon( 'chart', 16 ); ?> 采集统计</h2>

				<div class="hlx-stat-row">
					<div class="hlx-stat-box">
						<div class="hlx-stat-num"><?php echo esc_html( number_format_i18n( $hlx_stats['total'] ) ); ?></div>
						<div class="hlx-stat-label">累计采集</div>
					</div>
					<div class="hlx-stat-box">
						<div class="hlx-stat-num"><?php echo esc_html( number_format_i18n( $hlx_stats['today'] ) ); ?></div>
						<div class="hlx-stat-label">今天新增</div>
					</div>
					<div class="hlx-stat-box">
						<div class="hlx-stat-num"><?php echo esc_html( number_format_i18n( $hlx_stats['week'] ) ); ?></div>
						<div class="hlx-stat-label">近 7 天</div>
					</div>
					<div class="hlx-stat-box">
						<div class="hlx-stat-num"><?php echo esc_html( number_format_i18n( $hlx_stats['month'] ) ); ?></div>
						<div class="hlx-stat-label">近 30 天</div>
					</div>
				</div>
			</div>

			<div class="hlx-card hlx-card-wide">
				<h2 class="hlx-card-title"><?php echo hlx_icon( 'chart', 16 ); ?> 最近 7 天发布量</h2>
				<div class="hlx-chart">
					<?php foreach ( $hlx_stats['days'] as $hlx_day => $hlx_num ) : ?>
						<div class="hlx-chart-col" title="<?php echo esc_attr( $hlx_day . '：' . $hlx_num . ' 篇' ); ?>">
							<div class="hlx-chart-bar-wrap">
								<div class="hlx-chart-bar" style="height:<?php echo esc_attr( max( 3, round( $hlx_num / $hlx_max * 100 ) ) ); ?>%"></div>
							</div>
							<div class="hlx-chart-num"><?php echo esc_html( $hlx_num ); ?></div>
							<div class="hlx-chart-label"><?php echo esc_html( substr( $hlx_day, 5 ) ); ?></div>
						</div>
					<?php endforeach; ?>
				</div>
			</div>

			<?php if ( ! empty( $hlx_stats['cats'] ) ) : ?>
			<div class="hlx-card hlx-card-wide">
				<h2 class="hlx-card-title"><?php echo hlx_icon( 'folder', 16 ); ?> 分类分布（Top <?php echo count( $hlx_stats['cats'] ); ?>）</h2>
				<table class="widefat striped">
					<tbody>
					<?php $hlx_cat_max = max( 1, max( array_values( $hlx_stats['cats'] ) ) ); ?>
					<?php foreach ( $hlx_stats['cats'] as $hlx_cat => $hlx_num ) : ?>
						<tr>
							<td style="width:180px"><?php echo esc_html( $hlx_cat ); ?></td>
							<td>
								<div class="hlx-bar-track">
									<div class="hlx-bar-fill" style="width:<?php echo esc_attr( round( $hlx_num / $hlx_cat_max * 100 ) ); ?>%"></div>
								</div>
							</td>
							<td style="width:70px;text-align:right"><?php echo esc_html( $hlx_num ); ?> 篇</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			</div>
			<?php endif; ?>

			<div class="hlx-card hlx-card-wide">
				<h2 class="hlx-card-title"><?php echo hlx_icon( 'search', 16 ); ?> 数据健康度</h2>
				<table class="widefat striped">
					<tbody>
						<tr>
							<td style="width:240px">缺少特色图</td>
							<td><?php echo esc_html( $hlx_stats['no_image'] ); ?> 篇<span class="hlx-hint">（在「子比适配」页可开启自动设置）</span></td>
						</tr>
						<tr>
							<td>缺少付费配置</td>
							<td><?php echo esc_html( $hlx_stats['no_pay'] ); ?> 篇<span class="hlx-hint">（下载链接未被隐藏，检查子比适配设置）</span></td>
						</tr>
					</tbody>
				</table>
			</div>
		</div>
		<?php endif; ?>

		<?php if ( true ) : ?>
		<div class="hlx-tab-panel" data-tab="logs" <?php echo 'logs' === $active_tab ? '' : 'style="display:none"'; ?>>
			<div class="hlx-card hlx-card-wide">
				<h2 class="hlx-card-title"><?php echo hlx_icon( 'list', 16 ); ?> 运行日志（最近 <?php echo count( $last_logs ); ?> 条）</h2>
				<?php if ( ! empty( $last_logs ) ) : ?>
					<div class="hlx-log-scroll">
						<table class="widefat striped hlx-log-table">
							<tbody>
							<?php foreach ( array_slice( array_reverse( $last_logs ), 0, 100 ) as $log ) : ?>
								<tr>
									<td class="hlx-log-time"><?php echo esc_html( $log['time'] ?? '' ); ?></td>
									<td><?php echo esc_html( $log['msg'] ?? '' ); ?></td>
								</tr>
							<?php endforeach; ?>
							</tbody>
						</table>
					</div>
				<?php else : ?>
					<p class="description">暂无日志，运行一次采集后这里会显示记录。</p>
				<?php endif; ?>
			</div>
		</div>
		<?php endif; ?>

		<div class="hlx-card hlx-card-wide hlx-actions">
			<h2 class="hlx-card-title"><?php echo hlx_icon( 'rocket', 16 ); ?> 快捷操作 <span class="hlx-hint">结果原地更新，不刷新页面</span></h2>
			<div class="hlx-actions-grid">
				<form method="post" action="" class="hlx-action-form" id="hlx-form-runnow">
					<?php wp_nonce_field( 'hlx_run_now', 'hlx_run_now_nonce' ); ?>
					<span>每板块采集</span>
					<input type="number" name="hlx_run_count" value="10" min="1" max="50" class="small-text"> 篇
					<button type="submit" class="button button-primary" id="hlx-runnow-btn">立即采集</button>
					<span class="hlx-run-status"></span>
				</form>
				<form method="post" action="" class="hlx-action-form" id="hlx-form-preview">
					<?php wp_nonce_field( 'hlx_preview', 'hlx_preview_nonce' ); ?>
					<input type="hidden" name="hlx_list_nonce" value="<?php echo esc_attr( wp_create_nonce( 'hlx_autosave' ) ); ?>">
					<span>板块</span>
					<select id="hlx-preview-cat">
						<?php if ( $cats ) : ?>
							<?php foreach ( $cats as $cat_id => $cat_title ) : ?>
								<option value="<?php echo esc_attr( $cat_id ); ?>" <?php selected( 43, (int) $cat_id ); ?>><?php echo esc_html( $cat_title ); ?></option>
							<?php endforeach; ?>
						<?php else : ?>
							<option value="">⚠ 板块列表加载失败</option>
						<?php endif; ?>
					</select>
					<span>帖子</span>
					<select id="hlx-preview-post"><option value="">（板块最新一篇）</option></select>
					<button type="button" class="button" id="hlx-preview-reload" title="重新加载帖子列表">⟳</button>
					<button type="submit" class="button button-primary" id="hlx-preview-btn">生成预览</button>
				</form>
			</div>
			<div id="hlx-preview-out" style="display:none">
				<h3 class="hlx-preview-h">👁 前台渲染效果（与访客所见一致）</h3>
				<div class="hlx-preview-render" id="hlx-preview-render"></div>
				<p class="hlx-preview-note" id="hlx-preview-hint"></p>
				<details class="hlx-markup-details">
					<summary>开发者视图：区块 markup 原文（写入 post_content 的内容）</summary>
					<textarea readonly rows="18" class="hlx-code-view" id="hlx-preview-markup"></textarea>
				</details>
			</div>
		</div>
	</div>
		</div><!-- /hlx-content -->
		</div><!-- /hlx-layout -->
<style>
	/* ===== Tabler 设计令牌（MIT, tabler.dev）—— 全部作用域隔离，不污染 wp-admin ===== */
	.hlx-wrap{
		--hlx-primary:#066fd1;
		--hlx-primary-dark:#055cb0;
		--hlx-primary-light:#e8f1fc;
		--hlx-success:#2da44e;
		--hlx-success-light:#e9f7ee;
		--hlx-warning:#bf8700;
		--hlx-warning-light:#fff8dd;
		--hlx-danger:#d63939;
		--hlx-danger-light:#fce8e8;
		--hlx-body:#1d2327;
		--hlx-muted:#646970;
		--hlx-faint:#a7aaad;
		--hlx-border:#dce0e6;
		--hlx-border-light:#e9ecef;
		--hlx-bg:#f1f3f5;
		--hlx-card:#fff;
		--hlx-radius:8px;
		--hlx-radius-sm:6px;
		--hlx-radius-pill:100rem;
		--hlx-shadow-xs:0 1px 2px 0 rgba(9,30,66,.12);
		--hlx-shadow-sm:0 1px 3px 0 rgba(9,30,66,.16),0 1px 2px 0 rgba(9,30,66,.08);
		--hlx-shadow-lg:0 4px 6px -2px rgba(9,30,66,.08),0 10px 15px -3px rgba(9,30,66,.13);
		--hlx-font:0.875rem/1.55 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,"Helvetica Neue",sans-serif;
		font:var(--hlx-font);
		color:var(--hlx-body);
		max-width:1280px;
		margin-right:20px;
	}
	.hlx-wrap *{box-sizing:border-box}
	.hlx-wrap a{transition:color .15s ease,background .15s ease,border-color .15s ease}
	/* 头部：紧凑单行 */
	.hlx-head{display:flex;align-items:flex-end;justify-content:space-between;margin:0 0 18px;padding-bottom:14px;border-bottom:1px solid var(--hlx-border)}
	.hlx-title{margin:0;font-size:17px;font-weight:600;letter-spacing:-.01em;display:flex;align-items:center;gap:8px}
	.hlx-title .hlx-ver{background:var(--hlx-primary-light);color:var(--hlx-primary);border-radius:4px;font-size:11px;padding:1px 7px;font-weight:600}
	.hlx-subtitle{font-size:12px;color:var(--hlx-muted);margin-top:3px}

	/* ===== 页签面板（PHP 输出内联 display，JS 切换内联样式） ===== */
	.hlx-tab-panel.is-shown{animation:hlxFade .16s ease}
	@keyframes hlxFade{from{opacity:0}to{opacity:1}}

	/* ===== 布局：左侧竖向导航 ===== */
	.hlx-layout{display:flex;gap:20px;align-items:flex-start}
	.hlx-sidenav{flex:0 0 176px;position:sticky;top:46px;background:var(--hlx-card);border:1px solid var(--hlx-border);border-radius:var(--hlx-radius);padding:6px;box-shadow:var(--hlx-shadow-xs)}
	.hlx-nav-item{display:flex;align-items:center;gap:9px;padding:8px 12px;margin:1px 0;font-size:13px;font-weight:500;color:var(--hlx-muted);text-decoration:none;border-radius:var(--hlx-radius-sm);border-left:3px solid transparent;transition:background .12s,color .12s}
	.hlx-nav-item:hover{color:var(--hlx-body);background:var(--hlx-bg);text-decoration:none}
	.hlx-nav-item:focus{outline:2px solid var(--hlx-primary);outline-offset:-2px}
	.hlx-nav-item.is-active{color:var(--hlx-primary);background:var(--hlx-primary-light);border-left-color:var(--hlx-primary);font-weight:600}
	.hlx-nav-item .hlx-svg{opacity:.8}
	.hlx-nav-item.is-active .hlx-svg{opacity:1}
	.hlx-content{flex:1;min-width:0}
	@media (max-width:782px){
		.hlx-layout{flex-direction:column}
		.hlx-sidenav{position:static;flex:none;width:100%;display:flex;flex-wrap:wrap;gap:2px;padding:4px}
		.hlx-nav-item{flex:1 1 auto;border-left:0;border-bottom:2px solid transparent;padding:8px 10px;justify-content:center}
		.hlx-nav-item.is-active{border-left:0;border-bottom-color:var(--hlx-primary)}
	}

	/* ===== 卡片 ===== */
	.hlx-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,380px),1fr));gap:16px;margin-top:4px}
	.hlx-card{background:var(--hlx-card);border:1px solid var(--hlx-border);border-radius:var(--hlx-radius);padding:18px 20px;min-width:0;overflow:hidden}
	.hlx-card-wide{grid-column:1/-1}
	.hlx-card-title{display:flex;align-items:center;flex-wrap:wrap;gap:8px;margin:0 0 14px;padding-bottom:12px;border-bottom:1px solid var(--hlx-border-light);font-size:14px;font-weight:600;color:var(--hlx-body)}
	.hlx-card-title .hlx-svg{color:var(--hlx-primary)}

	/* ===== 表单 ===== */
	.hlx-card .form-table{margin:0;width:100%;table-layout:auto}
	.hlx-card .form-table th{width:1%;white-space:nowrap;padding:12px 16px 12px 0;vertical-align:top;font-weight:600;color:var(--hlx-body);font-size:13px}
	.hlx-card .form-table td{padding:12px 0;vertical-align:top;font-size:13px}
	.hlx-card .form-table tr:first-child th,.hlx-card .form-table tr:first-child td{padding-top:4px}
	.hlx-card .form-table .description{margin:6px 0 0;font-size:12px;color:var(--hlx-muted);line-height:1.6}
	.hlx-card input[type=text],.hlx-card input[type=number],.hlx-card input[type=password],
	.hlx-card select,.hlx-card textarea{max-width:100%;box-sizing:border-box;border:1px solid var(--hlx-border);border-radius:var(--hlx-radius-sm);min-height:34px;padding:4px 10px;transition:border-color .15s,box-shadow .15s}
	.hlx-wrap .button{min-height:34px;line-height:1.6}
	.hlx-card input[type=text]:focus,.hlx-card input[type=number]:focus,.hlx-card select:focus,.hlx-card textarea:focus{
		border-color:var(--hlx-primary);box-shadow:0 0 0 3px rgba(6,111,209,.15);outline:none}
	.hlx-card input.regular-text{width:100%;max-width:520px}
	.hlx-card input.small-text{width:80px}
	.hlx-card textarea.large-text{width:100%;font-size:12px}
	.hlx-cat-select{width:100%;max-width:100%;height:220px}
	/* 开关：Tabler 式胶囊 toggle */
	.hlx-switch,.hlx-radio{display:inline-flex;align-items:center;gap:6px;margin:4px 20px 6px 0;font-size:13px;line-height:1.5;vertical-align:middle}
	.hlx-card code{background:var(--hlx-bg);padding:1px 6px;border-radius:4px;font-size:11px;word-break:break-all;border:1px solid var(--hlx-border-light)}

	/* ===== 按钮 ===== */
	.hlx-wrap .button{border-radius:var(--hlx-radius-sm);border:1px solid var(--hlx-border);box-shadow:var(--hlx-shadow-xs);transition:all .15s ease;font-size:13px}
	.hlx-wrap .button:hover{border-color:var(--hlx-primary);color:var(--hlx-primary);box-shadow:var(--hlx-shadow-sm)}
	.hlx-wrap .button-primary{background:var(--hlx-primary);border-color:var(--hlx-primary)}
	.hlx-wrap .button-primary:hover{background:var(--hlx-primary-dark);border-color:var(--hlx-primary-dark)}
	.hlx-wrap .button:focus{box-shadow:0 0 0 3px rgba(6,111,209,.2)}

	/* ===== 统计数字卡 ===== */
	.hlx-stat-row{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,150px),1fr));gap:14px}
	.hlx-stat-box{background:none;border:0;border-left:1px solid var(--hlx-border);padding:2px 0 2px 18px;text-align:left}
	.hlx-stat-box:first-child{border-left:0;padding-left:0}
	.hlx-stat-num{font-size:24px;font-weight:700;color:var(--hlx-body);line-height:1.2;font-variant-numeric:tabular-nums}
	.hlx-stat-label{font-size:12px;color:var(--hlx-muted);margin-top:2px}

	/* ===== 徽章 ===== */
	.hlx-wrap .badge{display:inline-block;background:var(--hlx-bg);color:var(--hlx-muted);border-radius:4px;padding:1px 6px;font-size:11px;font-weight:500;border:1px solid var(--hlx-border-light)}

	/* ===== 任务面板 ===== */
	.hlx-task-global{margin:14px 0 18px;padding:16px 18px;background:var(--hlx-card);border:1px solid var(--hlx-border);border-left:4px solid var(--hlx-primary);border-radius:var(--hlx-radius);box-shadow:var(--hlx-shadow-xs)}
	.hlx-task-global.is-done{border-left-color:var(--hlx-success)}
	.hlx-task-global.is-error{border-left-color:var(--hlx-danger)}
	.hlx-task-bar{height:8px;background:var(--hlx-bg);border-radius:var(--hlx-radius-pill);overflow:hidden}
	.hlx-task-fill{height:100%;width:0;background:var(--hlx-primary);border-radius:var(--hlx-radius-pill);transition:width .4s ease}
	.hlx-task-fill.done{background:var(--hlx-success)}
	.hlx-task-fill.error{background:var(--hlx-danger)}
	.hlx-task-col{background:var(--hlx-bg);border-radius:var(--hlx-radius-sm);padding:10px 12px;min-width:0}
	.hlx-task-col li{font-size:12px;line-height:1.6;padding:3px 0;border-bottom:1px dashed var(--hlx-border-light);word-break:break-word;color:#3c434a}

	/* ===== Toast ===== */
	.hlx-toast{position:fixed;right:20px;bottom:20px;background:#1d2327;color:#fff;padding:11px 18px;border-radius:var(--hlx-radius);font-size:13px;line-height:1.5;box-shadow:var(--hlx-shadow-lg);z-index:100000;display:none;max-width:min(420px,calc(100vw - 40px));word-break:break-word}
	.hlx-toast.ok{border-left:3px solid var(--hlx-success)}
	.hlx-toast.err{border-left:3px solid var(--hlx-danger)}

	/* ===== 其余原有类保底 ===== */
	.hlx-hint{color:var(--hlx-faint);margin-left:8px;font-size:12px;font-weight:400;font-style:normal}
	.hlx-warn{color:var(--hlx-danger);font-weight:600}
	.hlx-notice{margin:12px 0 0}


	/* ===== 组件：任务面板细节 ===== */
	.hlx-task-head{display:flex;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:10px}
	.hlx-task-title{font-size:13px;font-weight:600}
	.hlx-task-badge{background:var(--hlx-primary);color:#fff;border-radius:var(--hlx-radius-pill);padding:2px 10px;font-size:11px;font-weight:600}
	.hlx-task-badge.done{background:var(--hlx-success)}
	.hlx-task-badge.error{background:var(--hlx-danger)}
	.hlx-task-hint{color:var(--hlx-muted);font-size:12px}
	.hlx-task-info{margin-top:8px;font-size:12px;color:var(--hlx-muted)}
	.hlx-task-log{margin-top:8px;max-height:150px;overflow-y:auto;background:var(--hlx-bg);border-radius:var(--hlx-radius-sm);padding:8px 12px;font-size:11px;line-height:1.7;color:#50575e;font-family:ui-monospace,Consolas,monospace}
	.hlx-task-log:empty{display:none}
	.hlx-task-details{margin-top:10px}
	.hlx-task-details summary{cursor:pointer;font-size:12px;color:var(--hlx-primary);font-weight:500;padding:2px 0}
	.hlx-task-cols{display:grid;grid-template-columns:1fr 1fr;gap:14px;margin-top:10px}
	.hlx-task-ok .hlx-task-col-h{color:var(--hlx-success)}
	.hlx-task-skip .hlx-task-col-h{color:var(--hlx-warning)}
	.hlx-task-col-h{font-size:12px;font-weight:600;margin-bottom:6px;color:#50575e}
	.hlx-task-col ul{margin:0;padding:0;list-style:none;max-height:180px;overflow-y:auto}
	.hlx-task-col li.hlx-empty{color:var(--hlx-faint);font-style:italic}

	/* ===== 组件：表格 / 日志 ===== */
	.hlx-log-scroll,.hlx-table-scroll{width:100%;max-width:100%;overflow-x:auto;-webkit-overflow-scrolling:touch;border:1px solid var(--hlx-border);border-radius:var(--hlx-radius);background:var(--hlx-card)}
	.hlx-table-scroll::-webkit-scrollbar,.hlx-log-scroll::-webkit-scrollbar{height:8px}
	.hlx-table-scroll::-webkit-scrollbar-thumb,.hlx-log-scroll::-webkit-scrollbar-thumb{background:#c3c4c7;border-radius:4px}
	#hlx-list-table{width:100%;min-width:640px;border:0;box-shadow:none;margin:0}
	#hlx-list-table th{padding:10px 12px;font-size:12px;color:var(--hlx-muted);background:var(--hlx-bg);border-bottom:1px solid var(--hlx-border);white-space:nowrap}
	#hlx-list-table td{padding:10px 12px;font-size:13px;vertical-align:middle}
	#hlx-list-table td:nth-child(3){min-width:240px;max-width:520px;word-break:break-word}
	#hlx-list-table td:nth-child(1),#hlx-list-table td:nth-child(2),#hlx-list-table td:nth-child(4),#hlx-list-table td:nth-child(5),#hlx-list-table td:nth-child(6),#hlx-list-table td:nth-child(7){white-space:nowrap}
	#hlx-list-table .hlx-sel-item{margin:0}
	#hlx-list-table .badge{background:var(--hlx-bg);color:var(--hlx-muted);border-radius:4px;padding:1px 6px;font-size:11px;border:1px solid var(--hlx-border-light)}
	.hlx-table-scroll + div{margin-top:12px}
	#hlx-list-prev:disabled,#hlx-list-next:disabled{opacity:.5;cursor:not-allowed}
	#hlx-sel-count{font-size:12px;color:var(--hlx-muted)}
	.hlx-log-table{min-width:520px;border:0;margin:0}
	.hlx-log-table td{padding:9px 12px;font-size:12px;vertical-align:top;word-break:break-word;line-height:1.6}
	.hlx-log-time{white-space:nowrap;width:150px;color:var(--hlx-faint);font-variant-numeric:tabular-nums}

	/* ===== 组件：统计图表 ===== */
	.hlx-chart{display:flex;align-items:flex-end;gap:10px;height:180px;padding:10px 0 0}
	.hlx-chart-col{flex:1;display:flex;flex-direction:column;align-items:center;min-width:0;height:100%}
	.hlx-chart-bar-wrap{flex:1;width:100%;display:flex;align-items:flex-end;justify-content:center}
	.hlx-chart-bar{width:60%;max-width:46px;background:var(--hlx-primary);border-radius:4px 4px 0 0;min-height:3px}
	.hlx-chart-num{font-size:12px;font-weight:600;color:#50575e;margin-top:5px;font-variant-numeric:tabular-nums}
	.hlx-chart-label{font-size:11px;color:var(--hlx-faint);white-space:nowrap}
	.hlx-bar-track{background:var(--hlx-bg);border-radius:var(--hlx-radius-pill);height:14px;overflow:hidden}
	.hlx-bar-fill{height:100%;background:var(--hlx-primary);border-radius:var(--hlx-radius-pill)}

	/* ===== 控件精修：胶囊开关（全页签生效） ===== */
	.hlx-switch input[type="checkbox"]{
		appearance:none;-webkit-appearance:none;
		flex:none;width:36px;height:20px;margin:0;
		background:#c8ccd1;border-radius:var(--hlx-radius-pill);
		position:relative;cursor:pointer;
		transition:background .15s ease;
	}
	.hlx-switch input[type="checkbox"]::after{
		content:"";position:absolute;top:2px;left:2px;width:16px;height:16px;
		background:#fff;border-radius:50%;box-shadow:0 1px 3px rgba(0,0,0,.25);
		transition:left .15s ease;
	}
	.hlx-switch input[type="checkbox"]:checked{background:var(--hlx-primary)}
	.hlx-switch input[type="checkbox"]:checked::after{left:18px}
	.hlx-switch input[type="checkbox"]:focus-visible{box-shadow:0 0 0 3px rgba(6,111,209,.2);outline:none}
	.hlx-switch input[type="checkbox"]:disabled{opacity:.5;cursor:not-allowed}

	/* ===== 选择卡片（单选）：文字在芯片内 ===== */
	.hlx-radio{position:relative;margin:4px 10px 4px 0;padding:7px 18px;background:var(--hlx-card);border:1px solid var(--hlx-border);border-radius:var(--hlx-radius-sm);color:var(--hlx-muted);font-size:13px;font-weight:500;cursor:pointer;transition:all .12s ease}
	.hlx-radio input[type="radio"]{position:absolute;opacity:0;pointer-events:none;margin:0}
	.hlx-radio:hover{border-color:var(--hlx-primary);color:var(--hlx-primary)}
	.hlx-radio.is-checked,
	.hlx-radio:has(input:checked){border-color:var(--hlx-primary);background:var(--hlx-primary-light);color:var(--hlx-primary);font-weight:600}
	.hlx-radio:has(input:focus-visible){box-shadow:0 0 0 3px rgba(6,111,209,.2);outline:none}

	/* ===== 状态徽章 ===== */
	.hlx-status-badge{display:inline-block;border-radius:4px;padding:2px 10px;font-size:12px;font-weight:600;margin-right:6px}
	.hlx-status-on{background:var(--hlx-success-light);color:var(--hlx-success)}
	.hlx-status-off{background:var(--hlx-warning-light);color:var(--hlx-warning)}

	/* ===== 确认对话框（模态框在 .hlx-wrap 外，需自带令牌） ===== */
	.hlx-modal-mask{
		--hlx-primary:#066fd1;--hlx-body:#1d2327;--hlx-muted:#646970;--hlx-faint:#a7aaad;
		--hlx-border:#dce0e6;--hlx-border-light:#e9ecef;--hlx-bg:#f1f3f5;--hlx-card:#fff;
		--hlx-radius:8px;--hlx-radius-sm:6px;--hlx-radius-pill:100rem;
		--hlx-shadow-lg:0 4px 6px -2px rgba(9,30,66,.08),0 10px 15px -3px rgba(9,30,66,.13);
		--hlx-warning:#bf8700;--hlx-warning-light:#fff8dd;--hlx-danger:#d63939;--hlx-danger-light:#fce8e8;
		--hlx-success:#2da44e;--hlx-success-light:#e9f7ee;
		position:fixed;inset:0;background:rgba(0,0,0,.45);z-index:100050;display:none;align-items:center;justify-content:center;
		font:0.875rem/1.55 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,"Helvetica Neue",sans-serif;
	}
	.hlx-modal-mask.show{display:flex}
	.hlx-modal{background:var(--hlx-card);border-radius:var(--hlx-radius);box-shadow:var(--hlx-shadow-lg);max-width:min(420px,calc(100vw - 40px));width:100%;padding:24px 26px;animation:hlxModalIn .18s ease}
	@keyframes hlxModalIn{from{opacity:0;transform:scale(.96) translateY(8px)}to{opacity:1;transform:none}}
	.hlx-modal-icon{width:40px;height:40px;border-radius:50%;background:var(--hlx-warning-light);color:var(--hlx-warning);display:flex;align-items:center;justify-content:center;font-size:18px;font-weight:700;margin-bottom:12px}
	.hlx-modal-icon.hlx-danger-icon{background:var(--hlx-danger-light);color:var(--hlx-danger)}
	.hlx-modal-title{font-size:15px;font-weight:600;margin-bottom:8px;color:var(--hlx-body)}
	.hlx-modal-text{font-size:13px;color:var(--hlx-muted);line-height:1.7;word-break:break-word}
	.hlx-modal-btns{display:flex;justify-content:flex-end;gap:10px;margin-top:20px}
	.hlx-modal-btns .button{min-width:88px}

	/* ===== 组件：文章管理 ===== */
	.hlx-manage-bar{display:flex;flex-wrap:wrap;align-items:center;gap:10px;margin-bottom:12px;padding:10px 12px;background:var(--hlx-bg);border-radius:var(--hlx-radius-sm)}
	.hlx-manage-bar select{max-width:200px}
	.hlx-danger{color:var(--hlx-danger)!important;border-color:var(--hlx-danger)!important}
	#hlx-mg-table td{font-size:13px}
	#hlx-mg-table tr.hlx-changed{background:var(--hlx-warning-light)}
	#hlx-mg-table tr.hlx-changed td:first-child{border-left:3px solid var(--hlx-warning)}
	#hlx-mg-table .hlx-mg-item{margin:0}

	/* ===== 日志分页 ===== */
	.hlx-log-pager{display:flex;align-items:center;justify-content:flex-end;gap:8px;padding:10px 12px;border-top:1px solid var(--hlx-border-light)}

	/* ===== 下拉加载失败态 ===== */
	.hlx-select-failed{border-color:var(--hlx-warning)!important;background:var(--hlx-warning-light)}
	.hlx-load-fail{display:flex;align-items:center;gap:8px;margin-top:8px;padding:8px 12px;background:var(--hlx-warning-light);border:1px solid #f0d8a8;border-radius:var(--hlx-radius-sm);font-size:12px;color:var(--hlx-warning)}
	.hlx-load-fail-icon{flex:none;width:18px;height:18px;border-radius:50%;background:var(--hlx-warning);color:#fff;display:flex;align-items:center;justify-content:center;font-size:12px;font-weight:700}

	/* ===== 组件：新手向导 ===== */
	.hlx-wizard{margin:0 0 18px;padding:14px 16px;background:var(--hlx-card);border:1px solid var(--hlx-border);border-radius:var(--hlx-radius)}
	.hlx-wizard-head{display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:12px;font-size:13px;font-weight:600}
	.hlx-wizard-badge{background:none;border:0;color:var(--hlx-primary);font-size:13px;font-weight:600;padding:0}
	.hlx-wizard-steps{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,230px),1fr));gap:14px}
	.hlx-wizard-step{display:flex;gap:10px;align-items:flex-start;padding:4px 0}
	.hlx-wizard-num{flex:none;width:20px;height:20px;background:var(--hlx-primary);color:#fff;border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:12px;font-weight:700;margin-top:1px}
	.hlx-wizard-t{font-size:13px;font-weight:600;margin-bottom:4px}
	.hlx-wizard-d{font-size:12px;color:var(--hlx-muted);line-height:1.7}
	.hlx-wizard-links{display:flex;flex-wrap:wrap;gap:8px;margin-top:14px}
	.hlx-wizard-links a{display:inline-flex;align-items:center;gap:6px;padding:5px 12px;background:var(--hlx-card);border:1px solid var(--hlx-border);border-radius:var(--hlx-radius-sm);font-size:12px;color:var(--hlx-body);text-decoration:none;box-shadow:var(--hlx-shadow-xs)}
	.hlx-wizard-links a:hover{color:var(--hlx-primary);border-color:var(--hlx-primary);background:var(--hlx-primary-light)}

	/* ===== 组件：预览 / 操作行 ===== */
	.hlx-autosave-bar{display:flex;align-items:center;gap:8px;margin-top:16px;min-height:30px;padding:8px 12px;background:var(--hlx-bg);border-radius:var(--hlx-radius-sm)}
	.hlx-autosave-status{font-size:12px;color:var(--hlx-muted);display:inline-flex;align-items:center;gap:6px}
	.hlx-autosave-status.saving{color:var(--hlx-warning)}
	.hlx-autosave-status.saved{color:var(--hlx-success)}
	.hlx-autosave-status.error{color:var(--hlx-danger)}
	.hlx-actions{margin-top:20px}
	.hlx-actions-grid{display:flex;flex-wrap:wrap;gap:14px 22px;align-items:center}
	.hlx-action-form{display:flex;flex-wrap:wrap;align-items:center;gap:8px;margin:0;font-size:13px}
	.hlx-action-form select{flex:1 1 140px;min-width:120px;max-width:320px}
	.hlx-action-form input[type=number]{flex:0 0 72px}
	.hlx-action-form .button{margin:0;flex:0 0 auto}
	.hlx-run-status{font-size:12px;color:var(--hlx-muted)}
	.hlx-preview-h{margin:20px 0 8px;font-size:13px;font-weight:600;color:#50575e}
	.hlx-preview-render{background:var(--hlx-card);border:1px solid var(--hlx-border);border-radius:var(--hlx-radius);padding:28px 32px;line-height:1.8;max-width:100%;overflow-x:auto;word-wrap:break-word}
	.hlx-preview-render img{max-width:100%;height:auto;border-radius:6px}
	.hlx-preview-render pre{background:#1e1e1e;color:#d4d4d4;padding:14px 16px;border-radius:var(--hlx-radius-sm);overflow-x:auto;font-family:ui-monospace,Consolas,monospace;font-size:12px;line-height:1.6;max-width:100%}
	.hlx-preview-note{color:var(--hlx-muted);font-size:12px;margin:10px 0 0;line-height:1.6}
	.hlx-markup-details{margin-top:16px}
	.hlx-markup-details summary{cursor:pointer;color:var(--hlx-primary);font-size:12px;font-weight:500;padding:4px 0}
	.hlx-code-view{width:100%;max-width:100%;box-sizing:border-box;font-family:ui-monospace,Consolas,Monaco,monospace;font-size:11px;line-height:1.55;background:#1e1e1e;color:#b5e853;border:none;border-radius:var(--hlx-radius);padding:14px 16px;white-space:pre;overflow-x:auto}

	/* ===== 窄屏：表格转卡片，避免中文被挤成一字一行 ===== */
	@media (max-width:782px){
		.hlx-wrap{margin-right:10px}
		.hlx-head{padding-bottom:10px}
		.hlx-card{padding:14px 14px}
		/* 表单：标签左对齐独立成行，控件全宽 */
		.hlx-card .form-table th{display:block;width:auto;text-align:left!important;padding:10px 0 4px!important;font-size:13px}
		.hlx-card .form-table td{display:block;padding:0 0 14px!important;text-align:left}
		.hlx-card .form-table td .description{margin-top:6px}
		.hlx-card input[type=text],.hlx-card input[type=number],.hlx-card input[type=password],
		.hlx-card select,.hlx-card textarea{width:100%!important;max-width:100%!important;font-size:16px;min-height:40px;padding:6px 12px}
		.hlx-card input.small-text{width:100%!important;max-width:140px!important}
		.hlx-card textarea.large-text{font-size:14px}
		.hlx-card input.regular-text{max-width:100%}
		.hlx-wrap .button{min-height:40px;padding:6px 16px}
		.hlx-cat-select{height:180px}
		/* 导航：单行横滑，不换行 */
		.hlx-sidenav{display:flex;flex-wrap:nowrap;overflow-x:auto;scrollbar-width:none;padding:4px;gap:2px}
		.hlx-sidenav::-webkit-scrollbar{display:none}
		.hlx-nav-item{flex:0 0 auto;border-bottom:0!important;border-left:0!important;padding:7px 12px}
		.hlx-nav-item.is-active{border-bottom:2px solid var(--hlx-primary)}
		.hlx-content{width:100%}
		.hlx-preview-render{padding:16px}
		.hlx-actions-grid{gap:10px}
		.hlx-action-form{width:100%}
		/* 下拉给足宽度，不再被压成小条 */
		.hlx-action-form select{flex:1 1 140px;min-width:120px;max-width:100%}
		.hlx-action-form input[type=number]{flex:0 0 72px}
		.hlx-action-form .button{flex:0 0 auto}

		/* 帖子列表：横向滑动查看，容器内滚动，页面不横向溢出 */
		.hlx-table-scroll{border-radius:6px}
		#hlx-list-table{min-width:620px}
		#hlx-list-table td{padding:9px 10px}
		#hlx-list-table th{padding:9px 10px}
		#hlx-list-table td:nth-child(3){min-width:200px;max-width:420px}

		/* 日志表同样横向滑动 */
		.hlx-log-scroll{width:100%;max-width:100%;overflow-x:auto;-webkit-overflow-scrolling:touch;border:1px solid #dcdcde;border-radius:8px;background:#fff}
		.hlx-log-table{min-width:520px;border:0;border-radius:0;margin:0}
		.hlx-log-table td{padding:9px 12px}
		.hlx-log-table .hlx-log-time{width:150px}
	}
	</style>
<script>
	(function(){
		'use strict';
		var forms = document.querySelectorAll('form.hlx-autoform');
		var ajaxUrl = <?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>;
		var saving = false;
		var pending = null;

		function toast(msg, cls){
			var el = document.querySelector('.hlx-toast');
			if(!el){ el = document.createElement('div'); el.className = 'hlx-toast'; document.body.appendChild(el); }
			el.textContent = msg;
			el.className = 'hlx-toast ' + cls;
			el.style.display = 'block';
			clearTimeout(el._t);
			el._t = setTimeout(function(){ el.style.display = 'none'; }, 2600);
		}

		function setStatus(form, text, cls){
			var s = form.querySelector('.hlx-autosave-status');
			if(s){ s.textContent = text; s.className = 'hlx-autosave-status ' + cls; }
		}

		function ajaxPost(data){
			return fetch(ajaxUrl, { method: 'POST', body: data, credentials: 'same-origin' })
				.then(function(res){ return res.json().then(function(j){ return { ok: res.ok, j: j }; }); });
		}

		/* ── 设置自动保存：改一项立即生效 ── */
		function saveForm(form){
			if(saving){ pending = form; return; }
			saving = true;
			var nonceInput = form.querySelector('[name="hlx_autosave_nonce"]');
			if(!nonceInput){ saving = false; return; }
			setStatus(form, '⏳ 正在生效…', 'saving');

			var fd = new FormData(form);
			fd.set('action', 'hlx_autosave');
			fd.set('nonce', nonceInput.value);

			ajaxPost(fd).then(function(r){
				saving = false;
				if(r.ok && r.j && r.j.success){
					setStatus(form, '✓ 已生效', 'saved');
					toast('✓ 设置已实时生效', 'ok');
				} else {
					var msg = (r.j && r.j.data && r.j.data.message) ? r.j.data.message : 'HTTP ' + (r.j ? '' : '响应异常');
					throw new Error(msg);
				}
				if(pending){ var p = pending; pending = null; saveForm(p); }
			}).catch(function(e){
				saving = false;
				setStatus(form, '✗ 保存失败：' + e.message, 'error');
				toast('✗ 自动保存失败：' + e.message, 'err');
			});
		}

		forms.forEach(function(form){
			form.addEventListener('change', function(e){
				if(e.target.name && e.target.name.indexOf('hlx_options') === 0){ saveForm(form); }
			});
			var typeTimer = null;
			form.addEventListener('input', function(e){
				if(e.target.name && e.target.name.indexOf('hlx_options') === 0
					&& e.target.matches('input[type=text],input[type=number],input[type=password],textarea')){
					clearTimeout(typeTimer);
					typeTimer = setTimeout(function(){ saveForm(form); }, 300);
				}
			});
		});

		/* ── 后台任务：启动 + 轮询（关页面也能继续跑） ── */
		var taskTimer = null;

		/* 页内确认对话框（替代原生 confirm），全插件统一 */
		/* 清理 Release 说明：去 Markdown 符号、去 SHA 块，返回纯文本 */
		function hlxCleanNote(md){
			var lines = String(md||'').split('\n');
			var out = [], inCode = false;
			lines.forEach(function(l){
				if(/^\s*```/.test(l)){ inCode = !inCode; return; }   // 代码块（SHA）整段跳过
				if(inCode) return;
				l = l.replace(/^#{1,6}\s*/,'').replace(/\*\*([^*]+)\*\*/g,'$1').replace(/^[-*]\s+/,'• ').trim();
				if(!l) return;
				if(/^SHA[-\s]?256/i.test(l)) return;
				out.push(l);
			});
			return out.join('\n');
		}
		/* 取第一行有内容的摘要（限长） */
		function hlxCleanNoteFirst(md, max){
			var clean = hlxCleanNote(md);
			var line = '';
			var ls = clean.split('\n');
			for(var i=0;i<ls.length;i++){ if(ls[i].trim()){ line = ls[i].trim(); break; } }
			if(line.length > max) line = line.slice(0,max) + '…';
			return line;
		}

		function hlxConfirm(text, opts){
			opts = opts || {};
			return new Promise(function(resolve){
				var mask = document.getElementById('hlx-confirm-mask');
				if(!mask){ resolve(window.confirm(text)); return; }
				document.getElementById('hlx-confirm-title').textContent = opts.title || '确认操作';
				document.getElementById('hlx-confirm-text').textContent = text;
				var icon = document.getElementById('hlx-confirm-icon');
				if(opts.danger){ icon.textContent = '!'; icon.classList.add('hlx-danger-icon'); }
				else { icon.textContent = '?'; icon.classList.remove('hlx-danger-icon'); }
				var ok = document.getElementById('hlx-confirm-ok');
				var no = document.getElementById('hlx-confirm-cancel');
				ok.textContent = opts.okText || '确定';
				ok.className = 'button button-primary' + (opts.danger ? ' hlx-danger' : '');
				mask.style.display = 'flex';
				function done(yes){
					mask.style.display = 'none';
					ok.removeEventListener('click', onOk);
					no.removeEventListener('click', onNo);
					mask.removeEventListener('click', onMask);
				}
				function onOk(){ done(); resolve(true); }
				function onNo(){ done(); resolve(false); }
				function onMask(e){ if(e.target === mask){ done(); resolve(false); } }
				ok.addEventListener('click', onOk);
				no.addEventListener('click', onNo);
				mask.addEventListener('click', onMask);
			});
		}

		function hlxTaskNonce(){
			var g = document.getElementById('hlx-global-task-nonce');
			if(g && g.value) return g.value;
			var el = document.querySelector('[name=hlx_autosave_nonce]');
			return el ? el.value : '';
		}

		function hlxEsc(s){
			return String(s == null ? '' : s).replace(/[&<>"']/g, function(c){
				return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c];
			});
		}

		function renderTask(st){
			var panel = document.getElementById('hlx-task-global');
			if(!panel) return;

			var badge = document.getElementById('hlx-task-badge');
			var fill  = document.getElementById('hlx-task-fill');
			var info  = document.getElementById('hlx-task-info');
			var hint  = document.getElementById('hlx-task-hint');
			var closeBtn = document.getElementById('hlx-task-close');

			panel.style.display = 'block';
			badge.className = 'hlx-task-badge';
			fill.className = 'hlx-task-fill';

			if(st.status === 'done'){
				badge.className += ' done'; badge.textContent = '已完成';
				fill.className += ' done'; fill.style.width = '100%';
				hint.textContent = st.summary || '采集完成';
				if(closeBtn) closeBtn.style.display = 'inline-block';
			} else if(st.status === 'error'){
				badge.className += ' error'; badge.textContent = '失败';
				fill.className += ' error'; fill.style.width = '100%';
				hint.textContent = st.message || '任务出错';
				if(closeBtn) closeBtn.style.display = 'inline-block';
			} else if(st.status === 'running'){
				badge.textContent = '采集中';
				fill.style.width = Math.min(95, 10 + (st.scanned || 0) * 3) + '%';
				hint.textContent = '可以关闭本页面，服务器会继续采集';
			} else {
				badge.textContent = '排队中'; fill.style.width = '5%';
				hint.textContent = '等待服务器执行…';
			}

			var parts = [];
			if(st.message) parts.push(st.message);
			parts.push('扫描 ' + (st.scanned || 0) + ' 篇');
			parts.push('发布 ' + (st.published || 0) + ' 篇');
			if(st.dup) parts.push('重复 ' + st.dup);
			if(st.skipped) parts.push('跳过 ' + st.skipped);
			if(st.started_at) parts.push('开始 ' + new Date(st.started_at * 1000).toLocaleTimeString());
			info.textContent = parts.join(' · ');

			// 已发布 / 未发布清单
			var okList = document.getElementById('hlx-task-ok-list');
			var skList = document.getElementById('hlx-task-skip-list');
			var okH    = document.getElementById('hlx-task-ok-h');
			var skH    = document.getElementById('hlx-task-skip-h');
			var pub    = st.published_titles || [];
			var skipT  = st.skipped_titles || [];

			if(okH) okH.textContent = '✓ 已发布 (' + pub.length + ')';
			if(skH) skH.textContent = '· 跳过 (' + skipT.length + ')';
			if(okList) okList.innerHTML = pub.length
				? pub.map(function(t){ return '<li>' + hlxEsc(t) + '</li>'; }).join('')
				: '<li class="hlx-empty">暂无</li>';
			if(skList) skList.innerHTML = skipT.length
				? skipT.map(function(t){ return '<li>' + hlxEsc(t) + '</li>'; }).join('')
				: '<li class="hlx-empty">暂无</li>';
		}

		function hlxPollTask(){
			var fd = new FormData();
			fd.set('action', 'hlx_task_status');
			fd.set('nonce', hlxTaskNonce());
			ajaxPost(fd).then(function(r){
				var st = (r.j && r.j.data && r.j.data.state) ? r.j.data.state : null;
				if(!st || !st.id) return;
				renderTask(st);
				if(st.status === 'done' || st.status === 'error'){
					clearInterval(taskTimer); taskTimer = null;
					// 页面加载时任务就已完成的（window.hlxSilentDone）不重复提示
					if(!window.hlxSilentDone){
						toast(st.status === 'done'
							? ('✓ 采集完成：' + (st.summary || ('发布 ' + st.published + ' 篇')))
							: ('✗ ' + (st.message || '任务失败')),
							st.status === 'done' ? 'ok' : 'err');
					}
				}
			}).catch(function(){});
		}

		function hlxBeginPolling(){
			if(taskTimer) clearInterval(taskTimer);
			hlxPollTask();
			taskTimer = setInterval(hlxPollTask, 2500);
		}

		function hlxStartTask(type, extra){
			window.hlxSilentDone = false; // 本页发起的任务，完成时要提示
			var fd = new FormData();
			fd.set('action', 'hlx_start_task');
			fd.set('task_type', type);
			fd.set('nonce', hlxTaskNonce());
			if(extra){ for(var k in extra){ if(extra.hasOwnProperty(k)) fd.set(k, extra[k]); } }
			return ajaxPost(fd);
		}

		var runForm = document.getElementById('hlx-form-runnow');
		if(runForm){
			runForm.addEventListener('submit', function(e){
				e.preventDefault();
				var btn  = document.getElementById('hlx-runnow-btn');
				var stat = runForm.querySelector('.hlx-run-status');
				var n    = runForm.querySelector('[name=hlx_run_count]').value || 10;
				btn.disabled = true;
				btn.textContent = '⏳ 启动中…';

				hlxStartTask('auto', { count: n }).then(function(r){
					btn.disabled = false;
					btn.textContent = '立即采集';
					if(r.j && r.j.success){
						stat.innerHTML = '<span style="color:#00a32a">✓ ' + (r.j.data.message || '任务已启动') + '</span>';
						hlxBeginPolling();
					} else {
						var msg = (r.j && r.j.data && r.j.data.message) ? r.j.data.message : '启动失败';
						stat.innerHTML = '<span style="color:#d63638">✗ ' + msg + '</span>';
						toast('✗ ' + msg, 'err');
					}
				}).catch(function(err){
					btn.disabled = false;
					btn.textContent = '立即采集';
					stat.innerHTML = '<span style="color:#d63638">✗ ' + err.message + '</span>';
				});
			});
		}

		/* ── 已采集文章管理：全选 / 批量操作 / 单篇同步 ── */
		function hlxMgSelected(){
			var out = [];
			document.querySelectorAll('.hlx-mg-item:checked').forEach(function(c){ out.push(c.value); });
			return out;
		}
		function hlxMgRefreshCount(){
			var el = document.getElementById('hlx-mg-count');
			if(el) el.textContent = '已选 ' + hlxMgSelected().length + ' 篇';
		}
		var mgAll = document.getElementById('hlx-mg-all');
		if(mgAll){
			mgAll.addEventListener('change', function(){
				document.querySelectorAll('.hlx-mg-item').forEach(function(c){ c.checked = mgAll.checked; });
				hlxMgRefreshCount();
			});
		}
		var mgAllHead = document.getElementById('hlx-mg-all-head');
		if(mgAllHead){
			mgAllHead.addEventListener('change', function(){
				document.querySelectorAll('.hlx-mg-item').forEach(function(c){ c.checked = mgAllHead.checked; });
				if(mgAll) mgAll.checked = mgAllHead.checked;
				hlxMgRefreshCount();
			});
		}
		document.querySelectorAll('.hlx-mg-item').forEach(function(c){
			c.addEventListener('change', hlxMgRefreshCount);
		});

		function hlxMgDoBatch(op, extra){
			var ids = hlxMgSelected();
			if(!ids.length){ toast('请先勾选文章', 'err'); return; }
			var fd = new FormData();
			fd.set('action', 'hlx_batch_posts');
			fd.set('op', op);
			fd.set('nonce', hlxTaskNonce());
			fd.set('ids', JSON.stringify(ids));
			if(extra){ for(var k in extra){ if(extra.hasOwnProperty(k)) fd.set(k, extra[k]); } }
			return ajaxPost(fd);
		}

		function hlxMgBatch(op, extra){
			var ids = hlxMgSelected();
			if(!ids.length){ toast('请先勾选文章', 'err'); return; }
			var fd = new FormData();
			fd.set('action', 'hlx_batch_posts');
			fd.set('op', op);
			fd.set('nonce', hlxTaskNonce());
			fd.set('ids', JSON.stringify(ids));
			if(extra){ for(var k in extra){ if(extra.hasOwnProperty(k)) fd.set(k, extra[k]); } }
			return ajaxPost(fd);
		}

		var mgMove = document.getElementById('hlx-mg-move');
		if(mgMove){
			mgMove.addEventListener('click', function(){
				var cat = document.getElementById('hlx-mg-cat').value;
				if(!cat){ toast('请选择目标分类', 'err'); return; }
				mgMove.disabled = true;
				mgMove.textContent = '处理中…';
				hlxMgBatch('move', { category: cat }).then(function(r){
					mgMove.disabled = false;
					mgMove.textContent = '移动';
					var d = (r.j && r.j.data) ? r.j.data : {};
					if(r.j && r.j.success){ toast('✓ ' + (d.message || '完成'), 'ok'); }
					else { toast('✗ ' + (d.message || '失败'), 'err'); }
				}).catch(function(e){
					mgMove.disabled = false;
					mgMove.textContent = '移动';
					toast('✗ ' + e.message, 'err');
				});
			});
		}

		/* 检查原帖改动：标记有更新的行 */
		var mgCheck = document.getElementById('hlx-mg-check');
		var changedIds = [];
		if(mgCheck){
			mgCheck.addEventListener('click', function(){
				var ids = hlxMgSelected();
				if(!ids.length){ toast('请先勾选要检查的文章', 'err'); return; }
				mgCheck.disabled = true;
				mgCheck.textContent = '检查中…';
				var fd = new FormData();
				fd.set('action', 'hlx_batch_posts');
				fd.set('op', 'check');
				fd.set('nonce', hlxTaskNonce());
				fd.set('ids', JSON.stringify(ids));
				ajaxPost(fd).then(function(r){
					mgCheck.disabled = false;
					mgCheck.textContent = '🔍 检查原帖改动';
					var d = (r.j && r.j.data) ? r.j.data : {};
					if(!(r.j && r.j.success)){ toast('✗ ' + (d.message || '失败'), 'err'); return; }
					// 清除旧标记
					document.querySelectorAll('#hlx-mg-table tr').forEach(function(tr){ tr.classList.remove('hlx-changed'); });
					changedIds = (d.changed || []).map(function(x){ return String(x.id); });
					changedIds.forEach(function(id){
						var tr = document.querySelector('#hlx-mg-table tr[data-id="' + id + '"]');
						if(tr){ tr.classList.add('hlx-changed'); }
					});
					var updBtn2 = document.getElementById('hlx-mg-update');
					if(updBtn2) updBtn2.style.display = changedIds.length ? 'inline-flex' : 'none';
					var nEl = document.getElementById('hlx-mg-chg-n');
					if(nEl) nEl.textContent = changedIds.length;
					toast('✓ ' + (d.message || '检查完成'), 'ok');
				}).catch(function(e){
					mgCheck.disabled = false;
					mgCheck.textContent = '🔍 检查原帖改动';
					toast('✗ ' + e.message, 'err');
				});
			});
		}

		/* 同步：只同步检查出有改动的 */
		var mgUpdate = document.getElementById('hlx-mg-update');
		if(mgUpdate){
			mgUpdate.addEventListener('click', function(){
				if(!changedIds.length){ toast('没有检查出有改动的文章', 'err'); return; }
				if(!confirm('确定同步 ' + changedIds.length + ' 篇有改动的文章？')) return;
				mgUpdate.disabled = true;
				mgUpdate.textContent = '同步中…';
				var fd = new FormData();
				fd.set('action', 'hlx_batch_posts');
				fd.set('op', 'republish');
				fd.set('nonce', hlxTaskNonce());
				fd.set('ids', JSON.stringify(changedIds));
				ajaxPost(fd).then(function(r){
					mgUpdate.disabled = false;
					mgUpdate.textContent = '同步有更新的（0）';
					var d = (r.j && r.j.data) ? r.j.data : {};
					if(r.j && r.j.success){ toast('✓ ' + (d.message || '完成'), 'ok'); changedIds = []; }
					else { toast('✗ ' + (d.message || '失败'), 'err'); }
				}).catch(function(e){
					mgUpdate.disabled = false;
					mgUpdate.textContent = '立即更新';
					toast('✗ ' + e.message, 'err');
				});
			});
		}

		var mgDel = document.getElementById('hlx-mg-del');
		if(mgDel){
			mgDel.addEventListener('click', function(){
				var ids = hlxMgSelected();
				if(!ids.length){ toast('请先勾选文章', 'err'); return; }
				hlxConfirm('确定删除选中的 ' + ids.length + ' 篇采集文章？图片会一并删除。', {title:'批量删除', danger:true, okText:'删除'}).then(function(yes){
					if(!yes) return;
					mgDel.disabled = true;
					mgDel.textContent = '删除中…';
					hlxMgDoBatch('delete').then(function(r){
						mgDel.disabled = false;
						mgDel.textContent = '删除';
						var d = (r.j && r.j.data) ? r.j.data : {};
						if(r.j && r.j.success){
						// 原地移除已删除的行，不刷新页面
						ids.forEach(function(id){
							var tr = document.querySelector('#hlx-mg-table tr[data-id="' + id + '"]');
							if(tr) tr.remove();
						});
						hlxMgRefreshCount();
						toast('✓ ' + (d.message || '完成'), 'ok');
					} else { toast('✗ ' + (d.message || '失败'), 'err'); }
					}).catch(function(e){
						mgDel.disabled = false;
						mgDel.textContent = '删除';
						toast('✗ ' + e.message, 'err');
					});
				});
			});
		}

		document.querySelectorAll('.hlx-mg-one-update').forEach(function(btn){
			btn.addEventListener('click', function(){
				var id = btn.dataset.id;
				btn.disabled = true;
				btn.textContent = '同步中…';
				var fd = new FormData();
				fd.set('action', 'hlx_update_post');
				fd.set('nonce', hlxTaskNonce());
				fd.set('article_id', id);
				ajaxPost(fd).then(function(r){
					btn.disabled = false;
					btn.textContent = '同步';
					var d = (r.j && r.j.data) ? r.j.data : {};
					if(r.j && r.j.success){ toast('✓ ' + (d.message || '已更新'), 'ok'); }
					else { toast('✗ ' + (d.message || '失败'), 'err'); }
				}).catch(function(e){
					btn.disabled = false;
					btn.textContent = '同步';
					toast('✗ ' + e.message, 'err');
				});
			});
		});

		/* ── 单选选择卡片：同步选中态类 ── */
		document.addEventListener('change', function(e){
			var input = e.target;
			if(!input || input.type !== 'radio' || !input.closest('.hlx-radio')) return;
			document.querySelectorAll('input[type=radio][name="' + input.name + '"]').forEach(function(r){
				var lb = r.closest('.hlx-radio');
				if(lb) lb.classList.toggle('is-checked', r.checked);
			});
		});
		// 初始态
		document.querySelectorAll('.hlx-radio input[type=radio]:checked').forEach(function(r){
			var lb = r.closest('.hlx-radio');
			if(lb) lb.classList.add('is-checked');
		});

		/* ── 页签无刷新切换（全部面板已常驻渲染） ── */
		function hlxSwitchTab(key, push){
			var panel = document.querySelector('.hlx-tab-panel[data-tab="' + key + '"]');
			if(!panel) return false;
			document.querySelectorAll('.hlx-tab-panel').forEach(function(p){
				var on = (p === panel);
				p.style.display = on ? 'block' : 'none';
				p.classList.toggle('is-shown', on);
			});
			document.querySelectorAll('.hlx-sidenav .hlx-nav-item').forEach(function(a){
				a.classList.toggle('is-active', a.dataset.tab === key);
			});
			if(push !== false){
				var u = '?post_type=post&page=huluxia2wp&tab=' + key;
				if(window.history && history.replaceState){
					try{ history.replaceState(null, '', u); }catch(e){ location.hash = key; }
				} else {
					location.hash = key;
				}
			}
			// 切到手动筛选/预览页时，懒加载需要的数据
			if(key === 'manual' && typeof loadList === 'function'){ try{ loadList(); }catch(e){} }
			return true;
		}
		document.querySelectorAll('.hlx-sidenav .hlx-nav-item').forEach(function(a){
			a.addEventListener('click', function(e){
				e.preventDefault();
				if(!hlxSwitchTab(a.dataset.tab)){ location.href = a.href; }
			});
		});
		window.addEventListener('popstate', function(){
			var m = /[?&]tab=([a-z]+)/.exec(location.search);
			if(m) hlxSwitchTab(m[1], false);
		});

		/* ── 运行日志分页（每页 20 条，客户端切片） ── */
		(function(){
			var rows = document.querySelectorAll('.hlx-log-table tbody tr');
			if(rows.length <= 20) return;
			var PAGE = 20, cur = 0, total = Math.ceil(rows.length / PAGE);
			function show(){
				rows.forEach(function(r, i){ r.style.display = (i >= cur*PAGE && i < (cur+1)*PAGE) ? '' : 'none'; });
				var info = document.getElementById('hlx-log-page-info');
				if(info) info.textContent = '第 ' + (cur+1) + ' / ' + total + ' 页';
			}
			var pager = document.getElementById('hlx-log-pager');
			if(pager) pager.style.display = 'flex';
			var prev = document.getElementById('hlx-log-prev');
			var next = document.getElementById('hlx-log-next');
			if(prev) prev.addEventListener('click', function(){ if(cur>0){ cur--; show(); } });
			if(next) next.addEventListener('click', function(){ if(cur<total-1){ cur++; show(); } });
			show();
		})();

		/* ── 板块列表重试 ── */
		document.addEventListener('click', function(e){
			var btn = e.target.closest('.hlx-cat-retry');
			if(!btn) return;
			e.preventDefault();
			btn.disabled = true;
			btn.textContent = '加载中…';
			var fd = new FormData();
			fd.set('action', 'hlx_refresh_categories');
			fd.set('nonce', hlxTaskNonce());
			ajaxPost(fd).then(function(r){
				btn.disabled = false;
				btn.textContent = '重试加载';
				var d = (r.j && r.j.data) ? r.j.data : {};
				if(!(r.j && r.j.success)){ toast('✗ ' + (d.message || '加载失败'), 'err'); return; }
				var cats = d.cats || {};
				var opts = '';
				for(var id in cats){ if(cats.hasOwnProperty(id)) opts += '<option value="' + hlxEsc(String(id)) + '">' + hlxEsc(String(cats[id])) + '（ID:' + hlxEsc(String(id)) + '）</option>'; }
				['hlx-categories','hlx-list-cat','hlx-preview-cat'].forEach(function(id){
					var sel = document.getElementById(id);
					if(!sel) return;
					sel.classList.remove('hlx-select-failed');
					sel.innerHTML = opts;
				});
				document.querySelectorAll('.hlx-load-fail').forEach(function(x){ x.remove(); });
				document.querySelectorAll('.hlx-cat-retry').forEach(function(x){ x.remove(); });
				toast('✓ ' + (d.message || '板块已加载'), 'ok');
			}).catch(function(err){
				btn.disabled = false;
				btn.textContent = '重试加载';
				toast('✗ ' + err.message, 'err');
			});
		});

		/* ── 新手向导：关闭 ── */
		var wzClose = document.getElementById('hlx-wizard-close');
		if(wzClose){
			wzClose.addEventListener('click', function(){
				var w = document.getElementById('hlx-wizard');
				if(w) w.style.display = 'none';
				var fd = new FormData();
				fd.set('action', 'hlx_autosave');
				fd.set('nonce', hlxTaskNonce());
				fd.set('patch', JSON.stringify({ hide_wizard: '1' }));
				ajaxPost(fd).catch(function(){});
			});
		}

		/* ── 在线更新：检查 / 一键更新 ── */
		var hlxUpdateInfo = null;

		var chkBtn = document.getElementById('hlx-check-update');
		var updBtn = document.getElementById('hlx-do-update');
		var ICON_REFRESH = '<svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M20 11a8 8 0 1 0-2.3 5.3"/><path d="M20 4v5h-5"/></svg>';
		var hlxUpdateInfo = null;

		function hlxUpdStatus(title, desc, mode){
			var st = document.getElementById('hlx-upd-status');
			if(!st) return;
			var t = document.getElementById('hlx-upd-status-title');
			var d = document.getElementById('hlx-upd-status-desc');
			var styles = {
				'':          {bg:'#f1f3f5', bar:'#a7aaad', tc:'#1d2327'},
				'latest':    {bg:'#e9f7ee', bar:'#2da44e', tc:'#2da44e'},
				'available': {bg:'#fff8dd', bar:'#bf8700', tc:'#bf8700'},
				'error':     {bg:'#fce8e8', bar:'#d63939', tc:'#d63638'}
			};
			var s = styles[mode || ''] || styles[''];
			st.style.background = s.bg;
			st.style.borderLeft = '3px solid ' + s.bar;
			t.style.color = s.tc;
			t.textContent = title;
			d.textContent = desc;
		}

		if(chkBtn){
			chkBtn.addEventListener('click', function(){
				chkBtn.disabled = true;
				chkBtn.textContent = '检查中…';
				var doBtn = document.getElementById('hlx-do-update');
				if(doBtn) doBtn.style.display = 'none';
				hlxUpdStatus('检查中…', '正在连接更新源', '');

				var fd = new FormData();
				fd.set('action', 'hlx_check_update');
				fd.set('nonce', hlxTaskNonce());

				ajaxPost(fd).then(function(r){
					chkBtn.disabled = false;
					chkBtn.innerHTML = ICON_REFRESH + ' 检查更新';
					var d = (r.j && r.j.data && r.j.data.update) ? r.j.data.update : null;
					if(!d){ hlxUpdStatus('检查失败', '接口无返回', 'error'); return; }
					if(d.error){ hlxUpdStatus('检查失败', d.error, 'error'); return; }

					hlxUpdateInfo = d;
					var firstLine = hlxCleanNoteFirst(d.note, 60);
					var desc = (d.date ? d.date + ' 发布' : '') + (firstLine ? ' · ' + firstLine : '');
					if(d.has_update){
						hlxUpdStatus('发现新版本 v' + d.latest, desc, 'available');
						if(doBtn) doBtn.style.display = 'inline-flex';
					} else {
						hlxUpdStatus('已是最新', '最新版本 v' + d.latest + (desc?' · '+desc:''), 'latest');
						if(doBtn) doBtn.style.display = 'none';
					}
					var log = document.getElementById('hlx-changelog');
					if(log){
						var clean = hlxCleanNote(d.note);
						if(clean){ log.textContent = clean; log.style.display = 'block'; }
						else { log.style.display = 'none'; }
					}
					var last = document.getElementById('hlx-update-last');
					if(last) last.textContent = '检查于 ' + new Date().toLocaleTimeString();
				}).catch(function(e){
					chkBtn.disabled = false;
					chkBtn.innerHTML = ICON_REFRESH + ' 检查更新';
					hlxUpdStatus('检查失败', e.message, 'error');
				});
			});
		}

		if(updBtn){
			updBtn.addEventListener('click', function(){
				if(!hlxUpdateInfo || !hlxUpdateInfo.url){ toast('请先检查更新', 'err'); return; }
				hlxConfirm('更新到 v' + hlxUpdateInfo.latest + '。更新前会自动备份当前版本。', {title:'软件更新', okText:'立即更新'}).then(function(yes){
					if(!yes) return;
					updBtn.disabled = true;
					updBtn.textContent = '更新中…';
					hlxUpdStatus('正在更新…', '下载并校验中，请勿关闭页面', '');

					var fd = new FormData();
					fd.set('action', 'hlx_do_update');
					fd.set('nonce', hlxTaskNonce());
					fd.set('url', hlxUpdateInfo.url);
					fd.set('sha256', hlxUpdateInfo.sha256 || '');

					ajaxPost(fd).then(function(r){
						updBtn.disabled = false;
						updBtn.textContent = '立即更新';
						var d = (r.j && r.j.data) ? r.j.data : {};
						if(r.j && r.j.success){
							// 原地更新版本显示，不刷新页面
							var cv = document.getElementById('hlx-cur-ver');
							if(cv && hlxUpdateInfo) cv.textContent = 'v' + hlxUpdateInfo.latest;
							hlxUpdStatus('更新完成 · 已是最新 v' + (hlxUpdateInfo ? hlxUpdateInfo.latest : ''), d.message || '', 'latest');
							toast('✓ 更新完成', 'ok');
						} else {
							hlxUpdStatus('更新失败', d.message || '未知错误（原版本未受影响）', 'error');
							toast('✗ ' + (d.message || '更新失败'), 'err');
						}
					}).catch(function(e){
						updBtn.disabled = false;
						updBtn.textContent = '立即更新';
						hlxUpdStatus('更新失败', e.message + '（原版本未受影响）', 'error');
					});
				});
			});
		}


		/* 清理孤儿图片 */
		var cleanBtn = document.getElementById('hlx-clean-img');
		if(cleanBtn){
			cleanBtn.addEventListener('click', function(){
				hlxConfirm('将扫描并删除「所属文章已不存在」的采集图片。', {title:'清理孤儿图片', danger:true, okText:'开始清理'}).then(function(yes){
				if(!yes) return;
				cleanBtn.disabled = true;
				var st = document.getElementById('hlx-clean-img-status');
				st.textContent = '清理中…';
				var fd = new FormData();
				fd.set('action', 'hlx_cleanup_images');
				fd.set('nonce', hlxTaskNonce());
				ajaxPost(fd).then(function(r){
					cleanBtn.disabled = false;
					var d = (r.j && r.j.data) ? r.j.data : {};
					if(r.j && r.j.success){
						st.innerHTML = '<span style="color:#00a32a">✓ ' + (d.message || '完成') + '</span>';
					} else {
						st.innerHTML = '<span style="color:#d63638">✗ ' + (d.message || '失败') + '</span>';
					}
					}).catch(function(e){
						cleanBtn.disabled = false;
						st.innerHTML = '<span style="color:#d63638">✗ ' + e.message + '</span>';
					});
				});
			});
		}

		/* 刷新 / 清除按钮 */
		var refreshBtn = document.getElementById('hlx-task-refresh');
		if(refreshBtn){
			refreshBtn.addEventListener('click', function(){
				refreshBtn.disabled = true;
				hlxPollTask();
				setTimeout(function(){ refreshBtn.disabled = false; }, 600);
			});
		}
		var closeBtn = document.getElementById('hlx-task-close');
		if(closeBtn){
			closeBtn.addEventListener('click', function(){
				var fd = new FormData();
				fd.set('action', 'hlx_task_clear');
				fd.set('nonce', hlxTaskNonce());
				ajaxPost(fd).then(function(){
					var p = document.getElementById('hlx-task-global');
					if(p) p.style.display = 'none';
				}).catch(function(){});
			});
		}

		/* 页面加载时若有任务在跑，自动接上进度 */
		(function(){
			var fd = new FormData();
			fd.set('action', 'hlx_task_status');
			fd.set('nonce', hlxTaskNonce());
			ajaxPost(fd).then(function(r){
				var st = (r.j && r.j.data && r.j.data.state) ? r.j.data.state : null;
				if(!st || !st.id) return;
				if(st.status === 'running' || st.status === 'queued'){
					renderTask(st); hlxBeginPolling();
				} else if(st.status === 'done' || st.status === 'error'){
					// 只显示最近 10 分钟内完成的任务，更早的不再打扰
					var fresh = st.finished_at && (Date.now()/1000 - st.finished_at) < 600;
					if(fresh){ renderTask(st); }
					// 标记静默：本次会话内不弹"采集完成"提示
					window.hlxSilentDone = true;
				}
			}).catch(function(){});
		})();


		/* ── 生成预览：AJAX 原地渲染 ── */
		var pvForm = document.getElementById('hlx-form-preview');
		if(pvForm){
			pvForm.addEventListener('submit', function(e){
				e.preventDefault();
				var btn = document.getElementById('hlx-preview-btn');
				btn.disabled = true;
				btn.textContent = '⏳ 抓取中…';

				var fd = new FormData();
				fd.set('action', 'hlx_preview');
				fd.set('nonce', pvForm.querySelector('[name=hlx_preview_nonce]').value);
				fd.set('cat', document.getElementById('hlx-preview-cat').value);
				fd.set('post_id', document.getElementById('hlx-preview-post').value || 0);

				ajaxPost(fd).then(function(r){
					btn.disabled = false;
					btn.textContent = '生成预览';
					var d = r.j && r.j.data ? r.j.data : {};
					if(r.ok && r.j && r.j.success){
						document.getElementById('hlx-preview-out').style.display = 'block';
						document.getElementById('hlx-preview-markup').value = d.markup || '';
						document.getElementById('hlx-preview-render').innerHTML = d.rendered || '';
						var hint = document.getElementById('hlx-preview-hint');
						if(hint){ hint.textContent = d.hint || ''; }
						toast('✓ 预览已生成：' + (d.title || '').slice(0, 30), 'ok');
					} else {
						toast('✗ ' + (d && d.message ? d.message : '预览失败'), 'err');
					}
				}).catch(function(err){
					btn.disabled = false;
					btn.textContent = '生成预览';
					toast('✗ 预览失败：' + err.message, 'err');
				});
			});
		}

		/* ── 手动筛选 ── */
		var listState = { page: 1 };

		var listForm = document.getElementById('hlx-form-list');
		if(listForm){
			listForm.addEventListener('submit', function(e){
				e.preventDefault();
				listState.page = 1;
				loadList();
			});
		}

		function loadList(){
			var btn = document.getElementById('hlx-list-btn');
			var stat = listForm.querySelector('.hlx-run-status');
			btn.disabled = true;
			btn.textContent = '⏳ 加载中…';
			stat.textContent = '';

			var fd = new FormData();
			fd.set('action', 'hlx_list_posts');
			fd.set('nonce', document.getElementById('hlx-list-nonce') ? document.getElementById('hlx-list-nonce').value : (document.querySelector('[name=hlx_list_nonce]')||{value:''}).value);
			fd.set('cat', document.getElementById('hlx-list-cat').value);
			fd.set('page', listState.page);
			fd.set('sort', document.getElementById('hlx-list-sort').value);

			ajaxPost(fd).then(function(r){
				var d = r.j && r.j.data ? r.j.data : {};
				btn.disabled = false;
				btn.textContent = '加载帖子';
				if(!r.j || !r.j.success){
					stat.innerHTML = '<span style="color:#d63638">✗ ' + (d.message || '加载失败') + '</span>';
					return;
				}
				var box = document.getElementById('hlx-list-box');
				box.style.display = 'block';
				var tb = document.querySelector('#hlx-list-table tbody');
				var rows = '';
				window.hlxListItems = window.hlxListItems || {};
				(d.items||[]).forEach(function(it){
					window.hlxListItems[it.id] = it;
					rows += '<tr>'
						+ '<td><input type="checkbox" class="hlx-sel-item" data-id="' + it.id + '"' + (it.quoted ? ' disabled' : '') + '></td>'
						+ '<td>' + it.id + '</td>'
						+ '<td>' + escHtml(it.title) + (it.quoted ? ' <span style="color:#8c8f94">（已采集）</span>' : '') + '</td>'
						+ '<td>' + it.reply + '</td><td>' + it.praise + '</td>'
						+ '<td>' + it.time + '</td>'
						+ '<td>' + (it.quoted ? '<span class="badge">已采集</span>' : '<span style="color:#8c8f94">未采集</span>') + '</td>'
						+ '</tr>';
				});
				tb.innerHTML = rows;
				var dd = r.j && r.j.data ? r.j.data : {};
				document.getElementById('hlx-list-page').textContent = '第 ' + (dd.page || listState.page) + ' 页';
				document.getElementById('hlx-list-next').disabled = !dd.hasMore;
				updateSelCount();
			}).catch(function(err){
				btn.disabled = false;
				btn.textContent = '加载帖子';
				stat.innerHTML = '<span style="color:#d63638">✗ ' + err.message + '</span>';
			});
		}

		function escHtml(s){ var d = document.createElement('div'); d.textContent = s || ''; return d.innerHTML; }

		function updateSelCount(){
			var n = document.querySelectorAll('.hlx-sel-item:checked').length;
			document.getElementById('hlx-sel-count').textContent = '已选 ' + n + ' 篇';
		}

		var listBox = document.getElementById('hlx-list-box');
		if(listBox){
			listBox.addEventListener('change', function(e){
				if(e.target.classList.contains('hlx-sel-item')) updateSelCount();
			});
			var selAllHead = document.getElementById('hlx-sel-all-head');
			if(selAllHead){
				selAllHead.addEventListener('change', function(){
					document.querySelectorAll('.hlx-sel-item:not(:disabled)').forEach(function(c){ c.checked = selAllHead.checked; });
					updateSelCount();
				});
			}
			var selAll = document.getElementById('hlx-sel-all');
			if(selAll){
				selAll.addEventListener('change', function(){
					document.querySelectorAll('.hlx-sel-item:not(:disabled)').forEach(function(c){ c.checked = selAll.checked; });
					updateSelCount();
				});
			}
			document.getElementById('hlx-list-prev').addEventListener('click', function(){
				if(listState.page > 1){ listState.page--; loadList(); }
			});
			document.getElementById('hlx-list-next').addEventListener('click', function(){
				listState.page++; loadList();
			});
			document.getElementById('hlx-sel-go').addEventListener('click', function(){
				var ids = [];
				var items = [];
				document.querySelectorAll('.hlx-sel-item:checked').forEach(function(c){
					var it = (window.hlxListItems || {})[c.dataset.id];
					if(it) items.push(it);
				});
				if(!items.length){ toast('请先勾选要采集的帖子', 'err'); return; }
				var btn = this;
				btn.disabled = true;
				btn.textContent = '⏳ 采集中（' + items.length + ' 篇）…';
				var fd = new FormData();
				fd.set('action', 'hlx_collect_selected');
				fd.set('nonce', (document.querySelector('[name=hlx_list_nonce]')||{value:''}).value);
				fd.set('items', JSON.stringify(items));
				ajaxPost(fd).then(function(r){
					var d = r.j && r.j.data ? r.j.data : {};
					btn.disabled = false;
					btn.textContent = '🚀 采集选中的帖子';
					if(r.ok && r.j && r.j.success){
						toast('✓ 采集完成：成功 ' + d.ok + '，重复 ' + d.dup + '，跳过 ' + d.skip, 'ok');
						loadList(); // 刷新状态列
					} else {
						toast('✗ ' + (d && d.message ? d.message : '采集失败'), 'err');
					}
				}).catch(function(err){
					btn.disabled = false;
					btn.textContent = '🚀 采集选中的帖子';
					toast('✗ 采集失败：' + err.message, 'err');
				});
			});
		}

		/* ── 预览帖子下拉 ── */
		var pvPostSel = document.getElementById('hlx-preview-post');
		var pvCatSel  = document.getElementById('hlx-preview-cat');
		var pvReload  = document.getElementById('hlx-preview-reload');
		if(pvPostSel && pvCatSel){
			function loadPreviewPosts(){
				var fd = new FormData();
				fd.set('action', 'hlx_list_posts');
				fd.set('nonce', pvForm.querySelector('[name=hlx_list_nonce]').value);
				fd.set('cat', pvCatSel.value);
				fd.set('page', '1');
				fd.set('sort', '0');
				pvPostSel.innerHTML = '<option>⏳ 加载中…</option>';
				ajaxPost(fd).then(function(r){
					var d = r.j && r.j.data ? r.j.data : {};
					if(!r.j || !r.j.success){ pvPostSel.innerHTML = '<option value="">加载失败</option>'; return; }
					var h = '<option value="">（板块最新一篇）</option>';
					(d.items||[]).forEach(function(it){
						h += '<option value="' + it.id + '">' + it.id + ' · ' + escHtml((it.title||'').slice(0,40)) + (it.quoted?'（已采集）':'') + '</option>';
					});
					pvPostSel.innerHTML = h;
				}).catch(function(){ pvPostSel.innerHTML = '<option value="">加载失败</option>'; });
			}
			pvCatSel.addEventListener('change', loadPreviewPosts);
			pvReload.addEventListener('click', loadPreviewPosts);
			loadPreviewPosts();
		}

		/* ── 环境诊断 ── */
		var diagBtn = document.getElementById('hlx-diag-btn');
		if(diagBtn){
			diagBtn.addEventListener('click', function(){
				diagBtn.disabled = true;
				diagBtn.textContent = '⏳ 检测中…';
				var fd = new FormData();
				fd.set('action', 'hlx_diagnostics');
				fd.set('nonce', document.getElementById('hlx-diag-nonce').value);
				ajaxPost(fd).then(function(r){
					diagBtn.disabled = false;
					diagBtn.textContent = '🔍 运行诊断';
					var out = document.getElementById('hlx-diag-out');
					out.style.display = 'block';
					var rg = (r.j && r.j.data) ? r.j.data : {};
					if(!(r.ok && r.j && r.j.success)){
						out.innerHTML = '<p style="color:#d63638">✗ ' + (rg.message || '诊断请求失败') + '</p>';
						return;
					}
					var checks = rg.checks || [];
					if(!checks.length){
						out.innerHTML = '<p style="color:#d63638">✗ 诊断没有返回数据（接口可能报错，请查看服务器错误日志）</p>';
						return;
					}
					var h = '<table class="widefat striped"><tbody>';
					checks.forEach(function(c){
						var mark = c.ok ? '<span style="color:#00a32a">✓</span>' : '<span style="color:#d63638">✗</span>';
						h += '<tr><td style="width:36px">' + mark + '</td><td style="width:240px">' + c.label + '</td><td>' + c.detail + '</td></tr>';
					});
					h += '</tbody></table>';
					out.innerHTML = h;
					toast('✓ 诊断完成', 'ok');
				}).catch(function(e){
					diagBtn.disabled = false;
					diagBtn.textContent = '🔍 运行诊断';
					toast('✗ 诊断失败：' + e.message, 'err');
				});
			});
		}
	})();
</script>
	<script>/* toast 容器占位 */</script>
	<div class="hlx-modal-mask" id="hlx-confirm-mask" style="display:none">
		<div class="hlx-modal" role="dialog" aria-modal="true">
			<div class="hlx-modal-icon" id="hlx-confirm-icon">?</div>
			<div class="hlx-modal-title" id="hlx-confirm-title">确认操作</div>
			<div class="hlx-modal-text" id="hlx-confirm-text"></div>
			<div class="hlx-modal-btns">
				<button type="button" class="button" id="hlx-confirm-cancel">取消</button>
				<button type="button" class="button button-primary" id="hlx-confirm-ok">确定</button>
			</div>
		</div>
	</div>
	<?php
}

/* ==================================================================
 * 9. 激活 / 停用 / 卸载
 * ================================================================== */

/**
 * 激活
 */
function hlx_activate(): void {
	$current = get_option( HLX_OPTION, array() );
	update_option( HLX_OPTION, array_merge( hlx_default_options(), is_array( $current ) ? $current : array() ) );

	hlx_reschedule_event();
}
register_activation_hook( __FILE__, 'hlx_activate' );

/**
 * 停用
 */
function hlx_deactivate(): void {
	wp_clear_scheduled_hook( HLX_CRON_HOOK );
}
register_deactivation_hook( __FILE__, 'hlx_deactivate' );

/**
 * 加载文本域
 */
function hlx_load_textdomain(): void {
	load_plugin_textdomain( 'huluxia2wp', false, dirname( plugin_basename( HLX_FILE ) ) . '/languages' );
}
add_action( 'plugins_loaded', 'hlx_load_textdomain' );
