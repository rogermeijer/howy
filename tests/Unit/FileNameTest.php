<?php

namespace Tests\Unit;

use App\Support\FileName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FileNameTest extends TestCase
{
    #[DataProvider('names')]
    public function test_a_name_someone_else_made_up_is_made_safe_to_show_and_download(string $given, string $clean): void
    {
        $this->assertSame($clean, FileName::clean($given));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function names(): array
    {
        return [
            'as it was' => ['Verlofregeling 2027 (één).pdf', 'Verlofregeling 2027 (één).pdf'],
            'folders' => ['../../etc/passwd', '-..-etc-passwd'],
            'windows folders' => ['C:\\temp\\a.pdf', 'C:-temp-a.pdf'],
            'turned around' => ["factuur\u{202E}fdp.exe", 'factuurfdp.exe'],
            'header' => ["a\r\nSet-Cookie: b.pdf", 'aSet-Cookie: b.pdf'],
            'null byte' => ["evil.php\0.pdf", 'evil.php.pdf'],
            'nothing left' => [" .\u{200B}. ", 'attachment'],
            'too long' => [str_repeat('a', 300).'.pdf', str_repeat('a', 196).'.pdf'],
        ];
    }
}
