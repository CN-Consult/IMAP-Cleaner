<?php

namespace ImapCleaner\Classification;

enum RuleScope: string
{
    case Sender = 'sender';
    case Domain = 'domain';
    case DomainGlob = 'domain_glob';
    case AddressGlob = 'address_glob';
    case Wildcard = 'wildcard';
}
