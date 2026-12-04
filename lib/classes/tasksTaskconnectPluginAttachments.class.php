<?php

class tasksTaskconnectPluginAttachments
{
    public static function upload(): array
    {
        $files = iterator_to_array(waRequest::file('files'), false);
        if (!$files || count($files) > 20) {
            throw new waException('Upload between 1 and 20 files in files[].', 400);
        }

        $names = [];
        foreach ($files as $file) {
            if (!$file->uploaded()) {
                throw new waException('One or more files could not be uploaded.', 400);
            }
            $name = $file->name;
            if ($name === '' || $name[0] === '.' || preg_match('~[/\\\\<>:"|?*\x00-\x1f]~', $name)
                || !preg_match('//u', $name)
                || trim($name, " .") !== $name || strlen($name) > 240) {
                throw new waException('Invalid attachment filename.', 400);
            }
            $names[] = mb_strtolower($name);
        }
        if (count(array_unique($names)) !== count($names)) {
            throw new waException('Attachment filenames must be distinct.', 400);
        }

        $handle = bin2hex(random_bytes(24));
        $hash = self::ownerHash($handle);
        try {
            $saved = (new tasksApiAttachmentAddHandler())->add(new tasksApiAttachmentAddRequest($hash, null, $files));
            if (count($saved) !== count($files)) {
                throw new waException('Could not store every attachment.', 500);
            }
        } catch (Throwable $e) {
            waFiles::delete(self::path($hash));
            throw $e;
        }

        return ['files_hash' => $handle, 'files' => $saved];
    }

    public static function withPending(tasksTaskconnectPluginInput $input, callable $save)
    {
        $handle = $input->string('files_hash', '', 48);
        if ($handle === '') {
            return $save(null);
        }
        if (!preg_match('/\A[0-9a-f]{48}\z/', $handle)) {
            throw new waException('Upload batch not found or already used.', 400);
        }
        $hash = self::ownerHash($handle);
        $claimed = $hash . '-saving';
        $path = self::path($hash);
        $claimedPath = self::path($claimed);
        if (!is_dir($path) || !@rename($path, $claimedPath)) {
            throw new waException('Upload batch not found or already used.', 400);
        }
        try {
            return $save($claimed);
        } finally {
            clearstatcache(true, $claimedPath);
            if (is_dir($claimedPath)) {
                rename($claimedPath, $path);
            }
        }
    }

    private static function ownerHash(string $handle): string
    {
        return 'taskconnect-' . wa()->getUser()->getId() . '-' . $handle;
    }

    private static function path(string $hash): string
    {
        return wa()->getTempPath('files', 'tasks') . '/' . $hash;
    }
}
