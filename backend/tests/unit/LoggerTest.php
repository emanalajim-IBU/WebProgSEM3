<?php

use PHPUnit\Framework\TestCase;

class LoggerTest extends TestCase
{
    public function test_a_huge_message_is_cut(): void
    {
        $folder = sys_get_temp_dir() . '/bms-logger-' . uniqid();
        mkdir($folder);
        Logger::setDirectory($folder);

        Logger::error(str_repeat('a', 100000));

        $this->assertLessThan(1100, filesize("$folder/error.log"));
        unlink("$folder/error.log");
        rmdir($folder);
        Logger::setDirectory(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bms-test-logs'); // back to the folder of bootstrap.php
    }
}
