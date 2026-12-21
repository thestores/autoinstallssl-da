<?php

declare(strict_types=1);

namespace SslPlugin\DirectAdmin;

use SslPlugin\Cpanel\ProofFile;
use SslPlugin\Panel\ProofException;

/**
 * Validation files, written by the core's home-bound writer (it only ever writes below the user's home).
 *
 * A website without a folder is a domain pointer that redirects: DirectAdmin answers every address of it, the
 * validation folder too, with a redirect to the domain, so a file cannot prove it. Such a name is refused here
 * with a reason the customer can act on, instead of letting an empty folder name reach the writer.
 */
final class ProofFiles implements \SslPlugin\Panel\ProofFiles
{
    /** a validation file's content is a few short lines */
    public const MAX_CONTENT = 4096;

    private readonly ProofFile $files;

    public function __construct(string $home)
    {
        $this->files = new ProofFile($home);
    }

    public function place(string $websiteFolder, string $fileName, string $content): string
    {
        // only what a certificate authority reads there: a .txt file of a few lines, never a script or a page the
        // web server would run (the host name's folder is in the server's default website)
        if (!self::validName($fileName)) {
            throw new ProofException(\SslPlugin\I18n\Lang::t('The certificate authority gave a file name the plugin does not accept.'));
        }
        if (strlen($content) > self::MAX_CONTENT || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $content) === 1) {
            throw new ProofException(\SslPlugin\I18n\Lang::t('The certificate authority gave a validation file the plugin does not accept.'));
        }
        if ($websiteFolder === Hostname::ROOT) {
            return self::placeForHostname($fileName, $content);
        }
        if (trim($websiteFolder) === '') {
            throw new ProofException(\SslPlugin\I18n\Lang::t('This domain pointer redirects to its domain, so the certificate authority cannot read a validation file on it. Choose a DNS record as the proof for this name.'));
        }

        return $this->files->place($websiteFolder, $fileName, $content);
    }

    public function remove(string $path): void
    {
        if (dirname($path) === Hostname::FOLDER) {
            if (ProofFile::safeName(basename($path)) && is_file($path) && !is_link($path) && fileowner($path) === posix_geteuid()) {
                @unlink($path);
            }

            return;
        }
        $this->files->remove($path);
    }

    public static function validName(string $fileName): bool
    {
        return preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,100}\.txt$/', $fileName) === 1;
    }

    /**
     * The server's host name is answered from the default website (/var/www/html), outside every home. The plugin
     * gave its validation folder to the account that orders the server certificate (Hostname::enable); the file
     * goes there only while that folder is this account's and no link.
     */
    private static function placeForHostname(string $fileName, string $content): string
    {
        $folder = Hostname::FOLDER;
        if (!ProofFile::safeName($fileName)) {
            throw new ProofException(\SslPlugin\I18n\Lang::t('The certificate authority gave a file name the plugin does not accept.'));
        }
        if (is_link(Hostname::ROOT . '/.well-known') || is_link($folder) || !is_dir($folder) || fileowner($folder) !== posix_geteuid()) {
            throw new ProofException(\SslPlugin\I18n\Lang::t('The validation folder of the server host name ({folder}) is not ready. Open AutoInstall SSL at the administrator level once, or let the next background run (five minutes) set it up again.', ['folder' => $folder]));
        }
        $path = $folder . '/' . $fileName;
        if (is_link($path)) {
            throw new ProofException(\SslPlugin\I18n\Lang::t('The validation file on the website is a link, so it was left alone.'));
        }
        if (is_file($path) && @file_get_contents($path) === $content) {
            return $path;
        }
        $temp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($temp, $content, LOCK_EX) === false || !@chmod($temp, 0644) || !@rename($temp, $path)) {
            @unlink($temp);
            throw new ProofException(\SslPlugin\I18n\Lang::t('The validation file could not be written to {folder}.', ['folder' => $folder]));
        }

        return $path;
    }
}
