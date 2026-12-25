<?php

namespace App\CodeChunking;

use App\Models\CodeFile;
use App\Models\CodeSymbol;
use App\PhpAnalysis\PhpFileInput;
use App\RepositoryScanning\RepositoryFilePolicy;
use Generator;

final readonly class ProductSourceChunker
{
    public const MAX_FILE_BYTES = 1_048_576;

    public const MAX_CHUNK_BYTES = 1400;

    private const MAX_LINES = 40;

    private const EXTENSIONS = [
        'PHP' => ['php'],
        'JavaScript' => ['js', 'jsx', 'mjs', 'cjs'],
        'TypeScript' => ['ts', 'tsx', 'mts', 'cts'],
        'Blade' => ['php'],
        'SQL' => ['sql'],
    ];

    public function __construct(private PhpCodeChunker $php, private RepositoryFilePolicy $policy) {}

    /** @return list<string> */
    public function languages(): array
    {
        return array_keys(self::EXTENSIONS);
    }

    public function includes(CodeFile $file): bool
    {
        $path = strtolower($file->path);
        $blade = str_ends_with($path, '.blade.php');

        return ! $this->policy->excludesFile($file->path)
            && $blade === ($file->language === 'Blade')
            && in_array(pathinfo($path, PATHINFO_EXTENSION), self::EXTENSIONS[$file->language] ?? [], true);
    }

    /**
     * @param  iterable<CodeSymbol>  $symbols
     * @return Generator<int, array{content:string,start_line:int,end_line:int,code_symbol_id:?int,metadata:array<string,mixed>}>
     */
    public function chunks(PhpFileInput $file, string $language, string $fileHash, iterable $symbols): Generator
    {
        if ($file->contents === '' || ! mb_check_encoding($file->contents, 'UTF-8')
            || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $file->contents) !== 0) {
            return;
        }

        $spans = $language === 'PHP' ? $this->php->chunks($file, $symbols) : [[
            'content' => $file->contents, 'start_line' => 1, 'code_symbol_id' => null,
            'metadata' => ['kind' => 'file', 'symbol_name' => null],
        ]];

        foreach ($spans as $span) {
            foreach ($this->windows($span['content'], $span['start_line']) as [$start, $end, $content]) {
                $contentHash = hash('sha256', $content);
                $kind = $span['metadata']['kind'];
                $name = $span['metadata']['symbol_name'];
                $version = ChunkingProfile::ProductSource->value;
                yield [
                    'content' => $content, 'start_line' => $start, 'end_line' => $end, 'code_symbol_id' => $span['code_symbol_id'],
                    'metadata' => [
                        'algorithm_version' => $version, 'path' => $file->path, 'language' => $language,
                        'kind' => $kind, 'symbol_name' => $name, 'file_hash' => $fileHash, 'content_hash' => $contentHash,
                        'stable_id' => hash('sha256', json_encode([
                            $version, $file->path, $fileHash, $start, $end, $contentHash, $kind, $name, $language,
                        ], JSON_THROW_ON_ERROR)),
                    ],
                ];
            }
        }
    }

    /** @return Generator<int, array{int,int,string}> */
    private function windows(string $content, int $firstLine): Generator
    {
        $lines = preg_split('/(?<=\n)|(?<=\r)(?!\n)/', $content, -1, PREG_SPLIT_NO_EMPTY);
        if ($lines === false) {
            return;
        }

        $start = $firstLine;
        $buffer = '';
        foreach ($lines as $offset => $line) {
            $number = $firstLine + $offset;
            $long = strlen($line) > self::MAX_CHUNK_BYTES;
            if ($long || strlen($buffer) + strlen($line) > self::MAX_CHUNK_BYTES || $number - $start === self::MAX_LINES) {
                if (trim($buffer) !== '') {
                    yield [$start, $number - 1, $buffer];
                }
                $buffer = '';
                $start = $number;
            }
            if ($long) {
                // Keep citations line-based and omit individual minified or very long lines.
                $start = $number + 1;

                continue;
            }
            $buffer .= $line;
        }
        if (trim($buffer) !== '') {
            yield [$start, $firstLine + count($lines) - 1, $buffer];
        }
    }
}
