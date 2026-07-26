import time
import logging
from datetime import datetime, timedelta
from typing import Optional, Dict
from aiogram import Bot
from core.config import Config
from core.storage import DataStorage
from core.localization import LocalizationService
from models.user import UserRole

class ModerationService:
    def __init__(self, bot: Bot, storage: DataStorage, l10n: LocalizationService):
        self.bot = bot
        self.storage = storage
        self.l10n = l10n
        self.rules_data = storage.load(Config.RULES_DATA_FILE, {})
        self.banned: Dict[int, datetime] = {}
        self.agent_cooldowns: Dict[int, float] = {}
        self.user_cooldowns: Dict[int, float] = {}
        self.chat_members_cache: Dict[int, bool] = {}

    async def is_user_in_chat(self, user_id: int, chat_id: int) -> bool:
        if user_id in self.chat_members_cache:
            return self.chat_members_cache[user_id]
        try:
            member = await self.bot.get_chat_member(chat_id, user_id)
            is_member = member.status in ["member", "administrator", "creator"]
            self.chat_members_cache[user_id] = is_member
            return is_member
        except Exception:
            return False

    def _get_role_priority(self, user_id: int, agents: dict) -> int:
        if str(user_id) in agents:
            role = agents[str(user_id)].get("role", "user")
            return UserRole(role).priority
        return UserRole.USER.priority

    async def perform_moderation(
        self,
        chat_id: int,
        user_id: int,
        action: str,
        reason: str,
        duration: Optional[int] = None,
        moderator_id: Optional[int] = None,
        agents: Optional[dict] = None
    ) -> bool:
        if not await self.is_user_in_chat(user_id, chat_id):
            return False

        actions_data = self.rules_data.get("moderation_actions", {})
        action_data = actions_data.get(action, {})
        if not action_data:
            return False

        try:
            user = await self.bot.get_chat(user_id)
            user_name = user.full_name or str(user_id)
        except:
            user_name = str(user_id)

        try:
            moderator = await self.bot.get_chat(moderator_id)
            moderator_name = moderator.full_name or str(moderator_id)
        except:
            moderator_name = str(moderator_id)

        if agents and self._get_role_priority(user_id, agents) >= self._get_role_priority(moderator_id, agents):
            logging.warning(f"Moderation blocked: {moderator_id} can't moderate {user_id}")
            return False

        if action == "kick":
            try:
                await self.bot.kick_chat_member(chat_id, user_id)
                await self.bot.unban_chat_member(chat_id, user_id)
            except Exception as e:
                logging.error(f"Kick error: {e}")
                return False
        elif action == "mute":
            try:
                duration_sec = (duration or Config.DEFAULT_MUTE_MINUTES) * 60
                until_date = datetime.now() + timedelta(seconds=duration_sec)
                await self.bot.restrict_chat_member(
                    chat_id, user_id,
                    can_send_messages=False,
                    until_date=until_date
                )
            except Exception as e:
                logging.error(f"Mute error: {e}")
                return False
        elif action == "ban":
            try:
                duration_hours = duration or Config.DEFAULT_BAN_HOURS
                await self.bot.kick_chat_member(
                    chat_id, user_id,
                    until_date=datetime.now() + timedelta(hours=duration_hours)
                )
                self.banned[user_id] = datetime.now() + timedelta(hours=duration_hours)
            except Exception as e:
                logging.error(f"Ban error: {e}")
                return False
        elif action == "unban":
            try:
                await self.bot.unban_chat_member(chat_id, user_id)
                if user_id in self.banned:
                    del self.banned[user_id]
            except Exception as e:
                logging.error(f"Unban error: {e}")
                return False

        title_ru = action_data.get("title_ru", action.upper())
        title_en = action_data.get("title_en", action.upper())
        desc_ru = action_data.get("desc_ru", "").format(
            user=user_name,
            duration=duration or action_data.get("duration", 0),
            reason=reason
        )
        desc_en = action_data.get("desc_en", "").format(
            user=user_name,
            duration=duration or action_data.get("duration", 0),
            reason=reason
        )
        message = f"""✦ {title_ru} / {title_en} ✦
{desc_ru}
{desc_en}
✦ Moderator: {moderator_name}
✦ Time: {time.strftime('%Y-%m-%d %H:%M:%S')}"""
        try:
            await self.bot.send_message(chat_id=chat_id, text=message, parse_mode="HTML")
        except:
            pass
        return True