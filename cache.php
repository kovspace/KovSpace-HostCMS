<?php

defined('HOSTCMS') || exit('HostCMS: access denied.');

/**
 *
 * if (KovSpace_Cache::check($cacheFile = 'google_merchant_'.$oShop->id.'.xml', 60)) {
 *      # Your code here...
 *      KovSpace_Cache::save($cacheFile);
 * }
 *
 * Cache wrapper
 *
 * @author KovSpace
 * @version 2024-10-18
 * @copyright © 2024 https://kovspace.com/
 */

class KovSpace_Cache
{
    public static string $dir = CMS_FOLDER . 'hostcmsfiles/cache/';
    public static string $clear = CMS_FOLDER . 'hostcmsfiles/cache/.clear';
    public static string $lock = CMS_FOLDER . 'hostcmsfiles/cache/.lock';

    /* Exclusion rules */
    public static function is_cache_deny(): ?bool
    {
        return Core_Auth::logged()
            || (defined('GIRVAS_AGENT_VIEW') && GIRVAS_AGENT_VIEW);
    }

    /* Check file exists and start buffering */
    public static function check(?string $filename, int $lifetime = 3600, bool $check = true): bool
    {
        if (self::is_cache_deny() || !$filename) {
            return true;
        }

        if (!$check) {
            return true;
        }

        // Раз в сутки инвалидируем поколение кэша (без массового unlink в веб-запросе)
        $clearTime = is_file(self::$clear) ? (int)@filemtime(self::$clear) : 0;
        if (!$clearTime || (time() - $clearTime) > 86400) {
            self::clear();
            $clearTime = is_file(self::$clear) ? (int)@filemtime(self::$clear) : time();
        }

        $filepath = self::$dir . $filename;
        $fileTime = is_file($filepath) ? (int)@filemtime($filepath) : 0;
        // Файл валиден, если создан после последней инвалидации и моложе lifetime
        if ($fileTime && $fileTime >= $clearTime && (time() - $fileTime) < $lifetime) {
            $content = file_get_contents($filepath);
            echo $content;
            return false;
        } else {
            ob_start();
            return true;
        }
    }

    /* End buffering and save file */
    public static function save(?string $filename, bool $save = true): void
    {
        if (self::is_cache_deny() || !$filename) {
            return;
        }

        if (!$save) {
            return;
        }

        $filepath = self::$dir . $filename;
        $content = ob_get_contents();
        ob_end_clean();
        file_put_contents($filepath, $content);
        echo $content;
    }

    /**
     * Инвалидация поколения кэша (без unlink всех файлов в HTTP-запросе).
     * Старые файлы перестают отдаваться; с диска их можно убрать отдельно из CLI.
     */
    public static function clear(): void
    {
        $lock = self::$lock;
        if (is_file($lock) && (time() - @filemtime(self::$clear)) > 10000) {
            @unlink($lock);
        }
        if (!is_file($lock)) {
            touch($lock);
            if (!is_dir(self::$dir)) {
                @mkdir(self::$dir, 0755, true);
            }
            file_put_contents(self::$clear, date('Y-m-d H:i:s'));
            @unlink($lock);
        }
    }
}
