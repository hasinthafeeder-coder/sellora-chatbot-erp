<?php

namespace App\Domain\Conversations\Enums;

enum ConversationEventType: string
{
    case HandoverRequested = 'handover_requested';
    case AgentAssigned = 'agent_assigned';
    case HumanTakeoverStarted = 'human_takeover_started';
    case AiResumed = 'ai_resumed';
    case InternalNoteAdded = 'internal_note_added';
    case ConversationResolved = 'conversation_resolved';
    case ConversationReopened = 'conversation_reopened';
    case HumanReplyAdded = 'human_reply_added';
}
