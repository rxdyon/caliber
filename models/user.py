# models/user.py
from enum import Enum
from dataclasses import dataclass
from typing import Optional

class UserRole(Enum):
    USER = "user"
    AGENT = "agent"
    MANAGER = "manager"
    ADMIN = "admin"
    OWNER = "owner"

    @property
    def priority(self) -> int:
        return {
            "user": 0,
            "agent": 70,
            "manager": 80,
            "admin": 90,
            "owner": 100
        }.get(self.value, 0)

@dataclass
class Agent:
    user_id: int
    role: UserRole
    username: Optional[str] = None
    full_name: Optional[str] = None

    def to_dict(self) -> dict:
        return {
            "role": self.role.value,
            "username": self.username,
            "full_name": self.full_name
        }

    @classmethod
    def from_dict(cls, user_id: int, data: dict) -> "Agent":
        return cls(
            user_id=user_id,
            role=UserRole(data.get("role", "user")),
            username=data.get("username"),
            full_name=data.get("full_name")
        )