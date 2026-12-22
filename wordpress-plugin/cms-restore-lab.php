<?php
/**
 * Plugin Name: CMS Restore Lab
 * Description: Безопасное учебное восстановление разрешённых каталогов wp-content из ZIP-архива в отдельную тестовую папку.
 * Version: 1.0.0
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Author: CMS Restore Lab
 */
if (!defined('ABSPATH')) { exit; }
final class CMS_Restore_Lab {
    const SLUG = 'cms-restore-lab';
    public static function init() { add_action('admin_menu', [__CLASS__, 'menu']); }
    public static function menu() {
        add_management_page('CMS Restore Lab', 'CMS Restore Lab', 'manage_options', self::SLUG, [__CLASS__, 'page']);
    }
    private static function allowed_roots() { return ['themes', 'plugins', 'uploads']; }
    public static function page() {
        if (!current_user_can('manage_options')) { wp_die(esc_html__('Недостаточно прав.', 'cms-restore-lab')); }
        echo '<div class="wrap"><h1>CMS Restore Lab</h1><p>Восстановление выполняется только в отдельный каталог внутри uploads/cms-restore-lab. Текущие файлы сайта не перезаписываются.</p>';
        if (!empty($_POST['crl_submit'])) {
            check_admin_referer('crl_restore_action', 'crl_nonce');
            $result = self::process_upload();
            if (is_wp_error($result)) echo '<div class="notice notice-error"><p>'.esc_html($result->get_error_message()).'</p></div>';
            else echo '<div class="notice notice-success"><p>Архив проверен и извлечён. Каталог: <code>'.esc_html($result).'</code></p></div>';
        }
        echo '<form method="post" enctype="multipart/form-data">';
        wp_nonce_field('crl_restore_action', 'crl_nonce');
        echo '<p><label for="crl_zip">ZIP-архив резервной копии</label><br><input required type="file" id="crl_zip" name="crl_zip" accept=".zip,application/zip"></p>';
        echo '<p><label><input type="checkbox" name="crl_confirm" value="1" required> Подтверждаю, что это проверенная копия и тестовая среда.</label></p>';
        submit_button('Проверить и восстановить', 'primary', 'crl_submit');
        echo '</form><h2>Ограничения</h2><ul><li>Принимаются только ZIP-файлы.</li><li>Разрешены только themes, plugins и uploads.</li><li>Запрещены traversal-пути и символические ссылки.</li><li>Архив извлекается в новую папку с временной меткой.</li><li>Права доступа не расширяются до 777.</li></ul></div>';
    }
    private static function process_upload() {
        if (empty($_POST['crl_confirm'])) return new WP_Error('confirm', 'Необходимо подтвердить тестовую среду.');
        if (empty($_FILES['crl_zip']) || !isset($_FILES['crl_zip']['error']) || $_FILES['crl_zip']['error'] !== UPLOAD_ERR_OK) return new WP_Error('upload', 'Не удалось загрузить архив.');
        if (!class_exists('ZipArchive')) return new WP_Error('zip', 'На сервере PHP не включено расширение ZipArchive.');
        $file = $_FILES['crl_zip'];
        if (!empty($file['size']) && (int)$file['size'] > 268435456) return new WP_Error('size', 'Размер архива превышает лимит 256 МБ.');
        $checked = wp_check_filetype_and_ext($file['tmp_name'], sanitize_file_name($file['name']), ['zip' => 'application/zip']);
        if (empty($checked['ext']) || strtolower($checked['ext']) !== 'zip') return new WP_Error('type', 'Разрешены только ZIP-архивы.');
        $zip = new ZipArchive();
        if ($zip->open($file['tmp_name']) !== true) return new WP_Error('archive', 'Архив повреждён или не может быть открыт.');
        $entries = [];
        $found = array_fill_keys(self::allowed_roots(), false);
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if (!$stat || !isset($stat['name'])) { $zip->close(); return new WP_Error('entry', 'Не удалось прочитать запись архива.'); }
            $name = str_replace('\\', '/', $stat['name']);
            if ($name === '' || $name[0] === '/' || preg_match('/^[A-Za-z]:/', $name) || preg_match('#(^|/)\.\.(/|$)#', $name) || strpos($name, "\0") !== false) { $zip->close(); return new WP_Error('path', 'В архиве обнаружен небезопасный путь.'); }
            $parts = explode('/', trim($name, '/'));
            if (count($parts) < 2 || $parts[0] !== 'wp-content' || !in_array($parts[1], self::allowed_roots(), true)) continue;
            $unixMode = (int)(($stat['external_attributes'] ?? 0) >> 16) & 0170000;
            if ($unixMode === 0120000) { $zip->close(); return new WP_Error('symlink', 'Символические ссылки в архиве запрещены.'); }
            $found[$parts[1]] = true;
            $entries[] = $name;
            if (count($entries) > 20000) { $zip->close(); return new WP_Error('count', 'Слишком много файлов в архиве.'); }
        }
        if (!in_array(true, $found, true)) { $zip->close(); return new WP_Error('structure', 'Не найдены каталоги wp-content/themes, plugins или uploads.'); }
        $base = trailingslashit(wp_upload_dir()['basedir']) . 'cms-restore-lab';
        if (!wp_mkdir_p($base)) { $zip->close(); return new WP_Error('mkdir', 'Не удалось создать каталог восстановления.'); }
        $target = trailingslashit($base) . 'restore-' . gmdate('Ymd-His') . '-' . wp_generate_password(5, false, false);
        if (!wp_mkdir_p($target)) { $zip->close(); return new WP_Error('target', 'Не удалось создать целевой каталог.'); }
        $realTarget = realpath($target);
        $prefix = 'wp-content/';
        foreach ($entries as $entry) {
            if (strpos($entry, $prefix) !== 0) continue;
            $relative = substr($entry, strlen($prefix));
            $top = strtok($relative, '/');
            if (!in_array($top, self::allowed_roots(), true)) continue;
            $destination = $target . '/wp-content/' . $relative;
            $parent = dirname($destination);
            if (!wp_mkdir_p($parent)) { $zip->close(); return new WP_Error('mkdir', 'Не удалось создать вложенный каталог.'); }
            $realParent = realpath($parent);
            if ($realParent === false || strpos($realParent, $realTarget . DIRECTORY_SEPARATOR) !== 0) { $zip->close(); return new WP_Error('escape', 'Путь извлечения выходит за пределы каталога.'); }
            $index = $zip->locateName($entry);
            if ($index === false) continue;
            if (substr($entry, -1) === '/') continue;
            $stream = $zip->getStream($entry);
            if (!$stream) { $zip->close(); return new WP_Error('read', 'Не удалось прочитать файл из архива.'); }
            $out = @fopen($destination, 'xb');
            if (!$out) { fclose($stream); $zip->close(); return new WP_Error('write', 'Не удалось записать файл в каталог восстановления.'); }
            $copied = stream_copy_to_stream($stream, $out);
            fclose($stream); fclose($out);
            if ($copied === false) { $zip->close(); return new WP_Error('copy', 'Ошибка копирования файла.'); }
            @chmod($destination, 0644);
        }
        $zip->close();
        return $target;
    }
}
CMS_Restore_Lab::init();
