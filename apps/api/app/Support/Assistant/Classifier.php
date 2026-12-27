<?php

namespace App\Support\Assistant;

interface Classifier
{
    public function classify(string $instructions, string $text): string;
}
