# models/action.py
from enum import Enum
from dataclasses import dataclass, field
from typing import Optional, Dict, Any, List
from datetime import datetime

class ActionType(Enum):
    QUESTION = "question"
    STAFF_REPORT = "staff"
    BUG_REPORT = "bug"
    BROADCAST = "broadcast"
    CREATE_INVITE = "create_invite"
    ADD_AGENT = "add_agent"
    REMOVE_AGENT = "remove_agent"
    ANSWER_USER = "answer_user"
    AI_CHAT = "ai_chat"
    MODERATION = "moderation"
    CANCEL = "cancel"

class ActionState(Enum):
    WAITING_INPUT = "waiting_input"
    PROCESSING = "processing"
    COMPLETED = "completed"
    CANCELLED = "cancelled"
    EXPIRED = "expired"

@dataclass
class ActionContext:
    user_id: int
    action_type: ActionType
    state: ActionState = ActionState.WAITING_INPUT
    created_at: datetime = field(default_factory=datetime.now)
    updated_at: datetime = field(default_factory=datetime.now)
    data: Dict[str, Any] = field(default_factory=dict)
    messages: List[str] = field(default_factory=list)
    expires_at: Optional[datetime] = None

    def to_dict(self) -> dict:
        return {
            "user_id": self.user_id,
            "action_type": self.action_type.value,
            "state": self.state.value,
            "created_at": self.created_at.isoformat(),
            "updated_at": self.updated_at.isoformat(),
            "data": self.data,
            "messages": self.messages,
            "expires_at": self.expires_at.isoformat() if self.expires_at else None
        }

    @classmethod
    def from_dict(cls, data: dict) -> "ActionContext":
        return cls(
            user_id=data["user_id"],
            action_type=ActionType(data["action_type"]),
            state=ActionState(data.get("state", "waiting_input")),
            created_at=datetime.fromisoformat(data["created_at"]) if "created_at" in data else datetime.now(),
            updated_at=datetime.fromisoformat(data["updated_at"]) if "updated_at" in data else datetime.now(),
            data=data.get("data", {}),
            messages=data.get("messages", []),
            expires_at=datetime.fromisoformat(data["expires_at"]) if data.get("expires_at") else None
        )

    def is_expired(self) -> bool:
        if self.expires_at:
            return datetime.now() > self.expires_at
        return False

    def add_message(self, text: str):
        self.messages.append(text)
        self.updated_at = datetime.now()

    def set_data(self, key: str, value: Any):
        self.data[key] = value
        self.updated_at = datetime.now()

    def get_data(self, key: str, default: Any = None) -> Any:
        return self.data.get(key, default)

@dataclass
class QuestionAction:
    token: str
    user_id: int
    question_text: str
    created_at: datetime = field(default_factory=datetime.now)
    is_answered: bool = False
    answered_by: Optional[int] = None
    answer_text: Optional[str] = None
    answered_at: Optional[datetime] = None
    dialog_history: List[dict] = field(default_factory=list)

    def to_dict(self) -> dict:
        return {
            "token": self.token,
            "user_id": self.user_id,
            "question_text": self.question_text,
            "created_at": self.created_at.isoformat(),
            "is_answered": self.is_answered,
            "answered_by": self.answered_by,
            "answer_text": self.answer_text,
            "answered_at": self.answered_at.isoformat() if self.answered_at else None,
            "dialog_history": self.dialog_history
        }

    @classmethod
    def from_dict(cls, data: dict) -> "QuestionAction":
        return cls(
            token=data["token"],
            user_id=data["user_id"],
            question_text=data["question_text"],
            created_at=datetime.fromisoformat(data["created_at"]) if "created_at" in data else datetime.now(),
            is_answered=data.get("is_answered", False),
            answered_by=data.get("answered_by"),
            answer_text=data.get("answer_text"),
            answered_at=datetime.fromisoformat(data["answered_at"]) if data.get("answered_at") else None,
            dialog_history=data.get("dialog_history", [])
        )

    def add_dialog_message(self, role: str, text: str):
        """Добавить сообщение в диалог"""
        self.dialog_history.append({
            "role": role,
            "text": text,
            "timestamp": datetime.now().isoformat()
        })

    def answer(self, agent_id: int, text: str):
        """Ответить на вопрос"""
        self.is_answered = True
        self.answered_by = agent_id
        self.answer_text = text
        self.answered_at = datetime.now()
        self.add_dialog_message("agent", text)

@dataclass
class InviteAction:
    token: str
    creator_id: int
    role: str
    expires_in_hours: float
    created_at: datetime = field(default_factory=datetime.now)
    invite_link: Optional[str] = None
    used: bool = False
    used_by: Optional[int] = None
    used_at: Optional[datetime] = None

    def to_dict(self) -> dict:
        return {
            "token": self.token,
            "creator_id": self.creator_id,
            "role": self.role,
            "expires_in_hours": self.expires_in_hours,
            "created_at": self.created_at.isoformat(),
            "invite_link": self.invite_link,
            "used": self.used,
            "used_by": self.used_by,
            "used_at": self.used_at.isoformat() if self.used_at else None
        }

    @classmethod
    def from_dict(cls, data: dict) -> "InviteAction":
        return cls(
            token=data["token"],
            creator_id=data["creator_id"],
            role=data["role"],
            expires_in_hours=data["expires_in_hours"],
            created_at=datetime.fromisoformat(data["created_at"]) if "created_at" in data else datetime.now(),
            invite_link=data.get("invite_link"),
            used=data.get("used", False),
            used_by=data.get("used_by"),
            used_at=datetime.fromisoformat(data["used_at"]) if data.get("used_at") else None
        )

    def use(self, user_id: int):
        self.used = True
        self.used_by = user_id
        self.used_at = datetime.now()

    def is_expired(self) -> bool:
        expire_time = self.created_at + timedelta(hours=self.expires_in_hours)
        return datetime.now() > expire_time

@dataclass
class ModerationAction:
    """Действие - модерация"""
    moderator_id: int
    target_id: int
    action_type: str  # ban, kick, mute, warn, unban
    reason: str
    duration: Optional[int] = None
    created_at: datetime = field(default_factory=datetime.now)
    executed_at: Optional[datetime] = None
    success: bool = False
    error_message: Optional[str] = None

    def to_dict(self) -> dict:
        return {
            "moderator_id": self.moderator_id,
            "target_id": self.target_id,
            "action_type": self.action_type,
            "reason": self.reason,
            "duration": self.duration,
            "created_at": self.created_at.isoformat(),
            "executed_at": self.executed_at.isoformat() if self.executed_at else None,
            "success": self.success,
            "error_message": self.error_message
        }

    @classmethod
    def from_dict(cls, data: dict) -> "ModerationAction":
        return cls(
            moderator_id=data["moderator_id"],
            target_id=data["target_id"],
            action_type=data["action_type"],
            reason=data["reason"],
            duration=data.get("duration"),
            created_at=datetime.fromisoformat(data["created_at"]) if "created_at" in data else datetime.now(),
            executed_at=datetime.fromisoformat(data["executed_at"]) if data.get("executed_at") else None,
            success=data.get("success", False),
            error_message=data.get("error_message")
        )

    def execute(self, success: bool, error: Optional[str] = None):
        """Выполнить действие"""
        self.executed_at = datetime.now()
        self.success = success
        self.error_message = error

@dataclass
class BroadcastAction:
    """Действие - рассылка"""
    sender_id: int
    message: str
    created_at: datetime = field(default_factory=datetime.now)
    sent_count: int = 0
    failed_count: int = 0
    recipients: List[int] = field(default_factory=list)
    completed: bool = False

    def to_dict(self) -> dict:
        return {
            "sender_id": self.sender_id,
            "message": self.message,
            "created_at": self.created_at.isoformat(),
            "sent_count": self.sent_count,
            "failed_count": self.failed_count,
            "recipients": self.recipients,
            "completed": self.completed
        }

    @classmethod
    def from_dict(cls, data: dict) -> "BroadcastAction":
        return cls(
            sender_id=data["sender_id"],
            message=data["message"],
            created_at=datetime.fromisoformat(data["created_at"]) if "created_at" in data else datetime.now(),
            sent_count=data.get("sent_count", 0),
            failed_count=data.get("failed_count", 0),
            recipients=data.get("recipients", []),
            completed=data.get("completed", False)
        )

    def add_recipient(self, user_id: int):
        if user_id not in self.recipients:
            self.recipients.append(user_id)

    def increment_sent(self):
        self.sent_count += 1

    def increment_failed(self):
        self.failed_count += 1

    def complete(self):
        self.completed = True