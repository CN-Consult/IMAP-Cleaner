<?php

namespace ImapCleaner\Classification;

enum RuleScope: string
{
    case Sender = 'sender';
    case Domain = 'domain';
    case Wildcard = 'wildcard';
}
