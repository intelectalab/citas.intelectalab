<?php

namespace App\Support\Assistant;

interface Writer
{
    public function write(string $system, string $prompt): string;
}
