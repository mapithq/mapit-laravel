<?php

namespace Mapit\Impact;

use Mapit\Graph\EdgeType;
use Mapit\Graph\NodeType;

/**
 * What "depends on" means, edge by edge (ADR 0033). The viewer receives the same
 * lists, so the command and the "What depends on this?" button agree.
 */
final class ImpactRules
{
    /** Walked backwards: the `from` of one of these depends on its `to`. */
    public const FOLLOW = [
        EdgeType::Contains, EdgeType::Includes, EdgeType::NavigatesTo, EdgeType::SubmitsTo, EdgeType::Triggers,
        EdgeType::HandledBy, EdgeType::ValidatedBy, EdgeType::AuthorizedBy, EdgeType::ProtectedBy, EdgeType::Calls,
        EdgeType::Reads, EdgeType::Writes, EdgeType::MapsToTable, EdgeType::Dispatches, EdgeType::Schedules,
        EdgeType::RequestsExternal, EdgeType::Manages, EdgeType::Registers,
    ];

    /** A redirect does not make an action depend on what the page it lands on does. */
    public const REDIRECT_FROM = NodeType::ControllerAction;

    /** Class-level nodes whose callers name a method: only callers of the affected method count. */
    public const METHOD_AWARE = [NodeType::Service, NodeType::Listener, NodeType::Job];

    /** An affected node of these types shows the page at the other end, without the walk continuing from it. */
    public const SHOWS = [
        'controller_action' => EdgeType::Renders,
        'route' => EdgeType::Renders,
        'service' => EdgeType::Renders,
        'resource' => EdgeType::Registers,
    ];

    /** @return array{follow: list<string>, redirect_from: string, method_aware: list<string>, shows: array<string, string>} */
    public static function toArray(): array
    {
        return [
            'follow' => array_map(static fn (EdgeType $t): string => $t->value, self::FOLLOW),
            'redirect_from' => self::REDIRECT_FROM->value,
            'method_aware' => array_map(static fn (NodeType $t): string => $t->value, self::METHOD_AWARE),
            'shows' => array_map(static fn (EdgeType $t): string => $t->value, self::SHOWS),
        ];
    }
}
