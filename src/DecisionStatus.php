<?php
declare(strict_types=1);

namespace Componenta\StateMachine;

enum DecisionStatus
{
    case Allowed;
    case Unavailable;
    case Blocked;
    case Ambiguous;
}
