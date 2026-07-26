# models/dialog.py
from dataclasses import dataclass, field
from datetime import datetime
from typing import List, Optional

@dataclass
class Dialog:
    token: str
    user_id: int
    messages: List[dict] = field(default_factory=list)
    created_at: datetime = field(default_factory=datetime.now)
    closed_at: Optional[datetime] = None

    def add_message(self, role: str, text: str):
        self.messages.append({
            "role": role,
            "text": text,
            "timestamp": datetime.now().isoformat()
        })

    def is_active(self) -> bool:
        return self.closed_at is None

    def to_dict(self) -> dict:
        return {
            "user_id": self.user_id,
            "messages": self.messages,
            "created_at": self.created_at.isoformat(),
            "closed_at": self.closed_at.isoformat() if self.closed_at else None
        }