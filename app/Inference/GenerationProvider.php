<?php

namespace App\Inference;

interface GenerationProvider
{
    public function generate(#[\SensitiveParameter] GenerationRequest $request): GenerationResult;
}
