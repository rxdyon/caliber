# models/invite.py
import time
from dataclasses import dataclass
from typing import Optional
from models.user import UserRole

@dataclass
class Invite:
    token: str
    creator_id: int
    role: UserRole
    created_at: float
    expires_at: float
    used: bool = False
    used_by: Optional[int] = None
    invite_link: Optional[str] = None
    link_expires: Optional[float] = None

    @property
    def is_expired(self) -> bool:
        return time.time() > self.expires_at

    @property
    def is_link_expired(self) -> bool:
        return self.link_expires and time.time() > self.link_expires

    def to_dict(self) -> dict:
        return {
            "creator": self.creator_id,
            "role": self.role.value,
            "created_at": self.created_at,
            "expires_at": self.expires_at,
            "used": self.used,
            "used_by": self.used_by,
            "invite_link": self.invite_link,
            "link_expires": self.link_expires
        }

    @classmethod
    def from_dict(cls, token: str, data: dict) -> "Invite":
        return cls(
            token=token,
            creator_id=data["creator"],
            role=UserRole(data.get("role", "user")),
            created_at=data["created_at"],
            expires_at=data["expires_at"],
            used=data.get("used", False),
            used_by=data.get("used_by"),
            invite_link=data.get("invite_link"),
            link_expires=data.get("link_expires")
        )