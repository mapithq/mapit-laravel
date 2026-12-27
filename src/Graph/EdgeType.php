<?php

namespace Mapit\Graph;

/** Edge catalogue: docs/graph-schema.md section 8. An edge outside it is a bug. */
enum EdgeType: string
{
    case Contains = 'contains';
    case Includes = 'includes';
    case Renders = 'renders';
    case NavigatesTo = 'navigates_to';
    case SubmitsTo = 'submits_to';
    case HandledBy = 'handled_by';
    case ProtectedBy = 'protected_by';
    case ValidatedBy = 'validated_by';
    case AuthorizedBy = 'authorized_by';
    case Calls = 'calls';
    case Reads = 'reads';
    case Writes = 'writes';
    case RelatesTo = 'relates_to';
    case MapsToTable = 'maps_to_table';
    case References = 'references';
    case Dispatches = 'dispatches';
    case Listens = 'listens';
    case Schedules = 'schedules';
    case Governs = 'governs';
    case RequestsExternal = 'requests_external';
    case Registers = 'registers';
    case Manages = 'manages';
    case Triggers = 'triggers';

    /** @return list<NodeType> */
    public function allowedFrom(): array
    {
        $actors = [NodeType::ControllerAction, NodeType::Service, NodeType::Listener, NodeType::Job, NodeType::Command];

        return match ($this) {
            self::Contains, self::Includes => [NodeType::Page],
            self::Renders => [NodeType::ControllerAction, NodeType::Route, NodeType::Service],
            self::NavigatesTo => [NodeType::UiElement, NodeType::ControllerAction, NodeType::Route],
            self::SubmitsTo => [NodeType::UiElement],
            self::HandledBy => [NodeType::Route],
            self::ProtectedBy => [NodeType::Route, NodeType::UiElement],
            self::ValidatedBy => [NodeType::ControllerAction],
            self::AuthorizedBy => [NodeType::ControllerAction, NodeType::Route, NodeType::UiElement],
            self::Calls, self::Reads, self::Writes, self::RequestsExternal => $actors,
            self::RelatesTo, self::MapsToTable => [NodeType::Model],
            self::Dispatches => [...$actors, NodeType::Model],
            self::Listens => [NodeType::Listener],
            self::Schedules => [NodeType::Scheduler],
            self::Governs => [NodeType::Policy],
            self::References => [NodeType::Table],
            self::Registers => [NodeType::Panel, NodeType::Resource],
            self::Manages => [NodeType::Resource],
            self::Triggers => [NodeType::UiElement],
        };
    }

    /** @return list<NodeType> */
    public function allowedTo(): array
    {
        return match ($this) {
            self::Contains => [NodeType::UiElement],
            self::NavigatesTo, self::SubmitsTo => [NodeType::Route],
            self::HandledBy => [NodeType::ControllerAction],
            self::Includes, self::Renders => [NodeType::Page],
            self::ProtectedBy => [NodeType::Middleware],
            self::ValidatedBy => [NodeType::FormRequest],
            self::AuthorizedBy => [NodeType::Policy],
            self::Calls => [NodeType::Service],
            self::Reads, self::Writes => [NodeType::Model, NodeType::Table],
            self::RelatesTo, self::Governs => [NodeType::Model],
            self::MapsToTable, self::References => [NodeType::Table],
            self::Dispatches => [NodeType::Event, NodeType::Job, NodeType::Notification, NodeType::Mailable],
            self::Schedules => [NodeType::Job, NodeType::Command],
            self::Listens => [NodeType::Event],
            self::RequestsExternal => [NodeType::ExternalApi],
            self::Registers => [NodeType::Resource, NodeType::Page],
            self::Manages => [NodeType::Model],
            self::Triggers => [NodeType::ControllerAction],
        };
    }
}
