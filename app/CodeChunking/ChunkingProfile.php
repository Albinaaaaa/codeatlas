<?php

namespace App\CodeChunking;

enum ChunkingProfile: string
{
    case PhpLines = PhpCodeChunker::VERSION;
    case ProductSource = 'product-source-v2';
}
