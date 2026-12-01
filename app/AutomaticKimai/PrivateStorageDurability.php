<?php
declare(strict_types=1);

namespace App\AutomaticKimai;

use RuntimeException;

/** Persist a private file and, on POSIX, its directory entry. */
class PrivateStorageDurability
{
    public function file(string $path): void
    {
        $file=fopen($path,'r+b');
        if (!$file)throw new RuntimeException('Cannot open private file for sync');
        try {
            if (!fsync($file))throw new RuntimeException('Cannot persist private file');
        } finally {fclose($file);}
    }

    public function directory(string $path): void
    {
        if (DIRECTORY_SEPARATOR!=='/')return;
        $dir=fopen($path,'r');
        if (!$dir)throw new RuntimeException('Cannot open private directory');
        try {
            if (!fsync($dir))throw new RuntimeException('Cannot persist private directory');
        } finally {fclose($dir);}
    }
}
