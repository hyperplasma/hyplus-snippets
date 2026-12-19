<?php
/**
 * 显示用户量
 * Shortcode: [hyplus_user_counter]
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

if ( ! defined( 'HYPLUS_UC_OPTION' ) ) {
    define( 'HYPLUS_UC_OPTION', 'site_count' );
}

/**
 * 获取客户端 IP（请求内缓存，避免多次解析）
 */
function hyplus_user_counter_get_client_ip() {
    static $ip = null;
    if ( $ip !== null ) {
        return $ip;
    }
    $ip = '';
    $keys = array( 'HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP', 'REMOTE_ADDR' );

    foreach ( $keys as $key ) {
        if ( empty( $_SERVER[ $key ] ) || ! is_string( $_SERVER[ $key ] ) ) {
            continue;
        }
        $value = $_SERVER[ $key ];
        $pos = strpos( $value, ',' );
        if ( $pos !== false ) {
            $value = substr( $value, 0, $pos );
        }
        $value = trim( $value );
        if ( $value !== '' && filter_var( $value, FILTER_VALIDATE_IP ) ) {
            $ip = $value;
            break;
        }
    }
    return $ip;
}

/**
 * 获取 UA（128 字节足够区分指纹，无需 512）
 */
function hyplus_user_counter_get_user_agent() {
    if ( empty( $_SERVER['HTTP_USER_AGENT'] ) || ! is_string( $_SERVER['HTTP_USER_AGENT'] ) ) {
        return 'unknown';
    }
    return substr( $_SERVER['HTTP_USER_AGENT'], 0, 128 );
}

/**
 * 指纹（32 位 hex 足够防碰撞）
 */
function hyplus_user_counter_get_fingerprint( $ip, $date, $user_agent ) {
    $salt = defined( 'AUTH_KEY' ) && AUTH_KEY ? AUTH_KEY : 'hyplus-user-counter';
    return substr( hash( 'sha256', $ip . '|' . $date . '|' . $user_agent . '|' . $salt ), 0, 32 );
}

/**
 * 当日日期（遵循 WP 时区，替代 date()）
 */
function hyplus_user_counter_today_date() {
    return wp_date( 'Ymd' );
}

/**
 * 读取计数数据
 */
function hyplus_user_counter_get_data() {
    $date = hyplus_user_counter_today_date();

    $data = wp_cache_get( 'site_count', 'hyplus_user_counter' );
    if ( ! is_array( $data ) ) {
        $data = get_option( HYPLUS_UC_OPTION );
        if ( ! is_array( $data ) ) {
            $data = array(
                'all'   => 0,
                'today' => 0,
                'date'  => $date,
                'log'   => array(),
            );
        }
        wp_cache_set( 'site_count', $data, 'hyplus_user_counter', HOUR_IN_SECONDS );
    }

    // 跨天重置
    if ( ! isset( $data['date'] ) || $data['date'] !== $date ) {
        $data['date']  = $date;
        $data['today'] = 0;
        $data['log']   = array();
    }

    $data['all']   = isset( $data['all'] ) ? absint( $data['all'] ) : 0;
    $data['today'] = isset( $data['today'] ) ? absint( $data['today'] ) : 0;
    $data['log']   = isset( $data['log'] ) && is_array( $data['log'] ) ? $data['log'] : array();

    return $data;
}

/**
 * 是否应该计数当前请求
 */
function hyplus_user_counter_should_track() {
    if ( is_admin() || wp_doing_ajax() || wp_doing_cron() ) {
        return false;
    }
    if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
        return false;
    }
    if ( is_feed() || is_robots() || is_trackback() || is_preview() ) {
        return false;
    }
    // 跳过管理员（如不想跳过可移除）
    if ( is_user_logged_in() && current_user_can( 'manage_options' ) ) {
        return false;
    }
    return true;
}

/**
 * 计数
 */
function hyplus_user_counter_track_visit() {
    if ( ! hyplus_user_counter_should_track() ) {
        return;
    }

    $ip = hyplus_user_counter_get_client_ip();
    if ( $ip === '' ) {
        return;
    }

    $date = hyplus_user_counter_today_date();
    $ua   = hyplus_user_counter_get_user_agent();
    $fp   = hyplus_user_counter_get_fingerprint( $ip, $date, $ua );

    $data = hyplus_user_counter_get_data();

    // 当天已统计过，直接返回
    if ( isset( $data['log'][ $fp ] ) ) {
        return;
    }

    $data['all']   = $data['all'] + 1;
    $data['today'] = $data['today'] + 1;
    // 只存指纹 key，不存 ip/ua/time，大幅减小 option 体积
    $data['log'][ $fp ] = 1;

    // 关键：第三个参数 autoload=false，避免每个页面都加载这个 option
    update_option( HYPLUS_UC_OPTION, $data, false );
    wp_cache_set( 'site_count', $data, 'hyplus_user_counter', HOUR_IN_SECONDS );
}
// 改用 wp 钩子：此时 is_feed/is_robots/current_user_can 判断才准确
add_action( 'wp', 'hyplus_user_counter_track_visit', 5 );

/**
 * 短代码（同请求内结果缓存）
 */
function hyplus_user_counter_shortcode() {
    static $output = null;
    if ( $output !== null ) {
        return $output;
    }

    $data  = hyplus_user_counter_get_data();
    $all   = $data['all'];
    $today = $data['today'];

    $output  = '<div style="text-align:center; margin: 20px 0;">';
    $output .= '<div style="text-align:center; padding: 10px 0">';
    $output .= '<span>当前是本站第&nbsp;<span style="color: #fd7a5e;">' . $today . '</span>&nbsp;次会话</span>';
    $output .= '</div>';
    $output .= '<div style="display:flex; justify-content:space-between; max-width:220px; margin:0 auto; padding:10px 0;">';
    $output .= '<span>今日会话数</span><span style="color:#fd7a5e;">' . $today . '</span>';
    $output .= '</div>';
    $output .= '<div style="display:flex; justify-content:space-between; max-width:220px; margin:0 auto; padding:10px 0;">';
    $output .= '<span>累计会话数</span><span style="color:#fd7a5e;">' . $all . '</span>';
    $output .= '</div>';
    $output .= '</div>';

    return $output;
}
add_shortcode( 'hyplus_user_counter', 'hyplus_user_counter_shortcode' );
?>