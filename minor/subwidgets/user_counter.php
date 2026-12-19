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

/* ---------- 工具函数 ---------- */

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

function hyplus_user_counter_get_user_agent() {
    if ( empty( $_SERVER['HTTP_USER_AGENT'] ) || ! is_string( $_SERVER['HTTP_USER_AGENT'] ) ) {
        return 'unknown';
    }
    return substr( $_SERVER['HTTP_USER_AGENT'], 0, 128 );
}

function hyplus_user_counter_get_fingerprint( $ip, $date, $user_agent ) {
    $salt = defined( 'AUTH_KEY' ) && AUTH_KEY ? AUTH_KEY : 'hyplus-user-counter';
    return substr( hash( 'sha256', $ip . '|' . $date . '|' . $user_agent . '|' . $salt ), 0, 32 );
}

function hyplus_user_counter_today_date() {
    return wp_date( 'Ymd' );
}

/* ---------- 数据读写 ---------- */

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

/* ---------- 访问计数 ---------- */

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
    if ( is_user_logged_in() && current_user_can( 'manage_options' ) ) {
        return false;
    }
    return true;
}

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

    if ( isset( $data['log'][ $fp ] ) ) {
        return;
    }

    $data['all']   = $data['all'] + 1;
    $data['today'] = $data['today'] + 1;
    $data['log'][ $fp ] = 1;

    // 第三个参数 autoload=false，避免每个页面都加载这个大 option
    update_option( HYPLUS_UC_OPTION, $data, false );
    wp_cache_set( 'site_count', $data, 'hyplus_user_counter', HOUR_IN_SECONDS );
}
add_action( 'wp', 'hyplus_user_counter_track_visit', 5 );

/* ---------- 短代码：数据驱动的 HTML 生成 ---------- */

function hyplus_user_counter_shortcode() {
    static $output = null;
    if ( $output !== null ) {
        return $output;
    }

    $data  = hyplus_user_counter_get_data();
    $all   = absint( $data['all'] );
    $today = absint( $data['today'] );

    // —— 可维护的样式常量：改颜色/间距只改这里 ——
    $accent      = '#fd7a5e';
    $value_style = 'color:' . $accent . ';';
    $row_style   = 'display:flex; justify-content:space-between; max-width:220px; margin:0 auto; padding:10px 0;';

    // —— 数据行：新增/删除一行只改这个数组 ——
    $rows = array(
        array( 'label' => '今日会话数', 'value' => $today ),
        array( 'label' => '累计会话数', 'value' => $all ),
    );

    $rows_html = '';
    foreach ( $rows as $row ) {
        $rows_html .= sprintf(
            '<div style="%1$s"><span>%2$s</span><span style="%3$s">%4$s</span></div>',
            $row_style,
            esc_html( $row['label'] ),
            $value_style,
            esc_html( $row['value'] )
        );
    }

    // —— 顶部说明行 + 数据行拼接 ——
    $output = implode( '', array(
        '<div style="text-align:center; margin:20px 0;">',
        sprintf(
            '<div style="text-align:center; padding:10px 0;"><span>当前是今日第&nbsp;<span style="%1$s">%2$s</span>&nbsp;次会话</span></div>',
            $value_style,
            esc_html( $today )
        ),
        $rows_html,
        '</div>',
    ) );

    return $output;
}
add_shortcode( 'hyplus_user_counter', 'hyplus_user_counter_shortcode' );
?>