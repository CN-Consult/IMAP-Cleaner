<?php

namespace ImapCleaner\Classification;

enum Verdict: string
{
    case Allow = 'white';
    case Gray = 'gray';
    case Spam = 'black';
    case Review = 'unknown';
}
