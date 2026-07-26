import os
import json
import time
import uuid
import asyncio
import logging
from datetime import datetime, timedelta
from typing import Optional, Dict, Any, Set, List, Union
from dataclasses import dataclass, field
from enum import Enum

import g4f
import psutil
from dotenv import load_dotenv
from aiogram import Bot, Dispatcher, types
from aiogram.types import (
    ReplyKeyboardMarkup, KeyboardButton, 
    InlineKeyboardMarkup, InlineKeyboardButton,
    ChatMemberUpdated
)
from aiogram.contrib.middlewares.logging import LoggingMiddleware
from aiogram.utils.exceptions import (
    ChatNotFound,
    BotBlocked,
    TelegramAPIError,
    RetryAfter,
    MessageToDeleteNotFound,
    MessageCantBeDeleted,
    MessageIdInvalid,
    CantParseEntities,
    MessageNotModified,
    MessageTextIsEmpty,
    WrongFileIdentifier,
    InvalidQueryID,
    BadRequest
)

load_dotenv()

logging.basicConfig(level=logging.INFO, format='%(asctime)s - %(levelname)s - %(message)s')
logger = logging.getLogger(__name__)


class Config:
    BOT_TOKEN: str = os.getenv("BOT_TOKEN", "8711636633:AAGZM-MGAknJi5mPrMGmy2GBFMuGii1-O2w")
    ADMIN_CHAT_ID: int = int(os.getenv("ADMIN_CHAT_ID", "-1004436207910"))
    LOG_LEVEL: str = os.getenv("LOG_LEVEL", "INFO")
    
    RULES_FILE: str = "data/general_rules.txt"
    AGENTS_FILE: str = "data/general_agents.json"
    TOKENS_FILE: str = "data/tokens.json"
    INVITES_FILE: str = "data/invites.json"
    MESSAGES_FILE: str = "data/messages.json"
    PREFIXES_FILE: str = "data/prefixes.json"
    RULES_DATA_FILE: str = "data/rules.json"
    LOGS_FILE: str = "data/agent_logs.json"
    
    AI_MODEL: str = "gpt-4o-mini"
    AI_TEMPERATURE: float = 0.1
    AI_TIMEOUT: int = 15
    AI_CONTEXT_SIZE: int = 6
    
    SPAM_WINDOW: int = 60
    SPAM_LIMIT: int = 25
    QUESTION_COOLDOWN: int = 15
    
    DEFAULT_MUTE_MINUTES: int = 5
    DEFAULT_BAN_HOURS: int = 24
    
    @classmethod
    def validate(cls) -> bool:
        if not cls.BOT_TOKEN or not cls.ADMIN_CHAT_ID:
            logger.error("BOT_TOKEN and ADMIN_CHAT_ID are required!")
            return False
        return True


class SupportBot:
    VERSION = "2.0.0"
    CODE_NAME = "NOVA"
    
    def __init__(self, token: str, admin_chat: int):
        self.token = token
        self.admin_chat = admin_chat
        self.bot = Bot(token=token)
        self.dp = Dispatcher(self.bot)
        
        # Инициализация
        self.storage = DataStorage()
        self.l10n = LocalizationService(self.storage)
        self.ai = AIService(self.storage, self.l10n)
        self.moderation = ModerationService(self.bot, self.storage, self.l10n)
        
        self.agents = self.storage.load(Config.AGENTS_FILE, {"8793364398": {"role": "manager"}})
        self.invites = self.storage.load(Config.INVITES_FILE, {})
        self.tokens_data = self.storage.load(Config.TOKENS_FILE, {})
        self.prefixes = self.storage.load(Config.PREFIXES_FILE, {})
        
        self.banned = {}
        self.ai_users = set()
        self.actions = {}
        self.stats = {"users": set(), "messages": 0}
        self.spam = {}
        self.pending_questions = self.tokens_data
        self.active_dialogs = {}
        self.dialog_history = {}
        self.msg_links = {}
        self.sent_welcome = set()
        self.start_time = datetime.now()
        
        self._setup_handlers()
    
    def _setup_handlers(self):
        @self.dp.message_handler(commands=['start'])
        async def start_command(message: types.Message):
            await message.reply(f"✦ Bot v{self.VERSION} {self.CODE_NAME} is running!", parse_mode="HTML")
        
        @self.dp.message_handler(commands=['version'])
        async def version_command(message: types.Message):
            await message.reply(f"✦ Bot v{self.VERSION} {self.CODE_NAME}", parse_mode="HTML")
    
    async def run(self):
        print(f"\n✦ HypeGO v{self.VERSION} {self.CODE_NAME}")
        print(f"✦ Time: {datetime.now().strftime('%Y-%m-%d %H:%M:%S')}")
        print(f"✦ Bot started successfully!\n")
        
        logger.info("Bot started")
        await self.dp.start_polling(self.bot, allowed_updates=["message", "chat_member"])


class DataStorage:
    def __init__(self, base_path: str = "data"):
        self.base_path = base_path
        os.makedirs(base_path, exist_ok=True)
    
    def load(self, filename: str, default: Any = None) -> Any:
        path = os.path.join(self.base_path, filename)
        if not os.path.exists(path):
            return default
        try:
            with open(path, 'r', encoding='utf-8') as f:
                return json.load(f)
        except:
            return default
    
    def save(self, filename: str, data: Any) -> bool:
        path = os.path.join(self.base_path, filename)
        try:
            with open(path, 'w', encoding='utf-8') as f:
                json.dump(data, f, ensure_ascii=False, indent=2)
            return True
        except:
            return False


class LocalizationService:
    def __init__(self, storage: DataStorage):
        self.storage = storage
        self.user_lang: Dict[int, str] = {}
    
    def get_lang(self, user_id: int) -> str:
        return self.user_lang.get(user_id, 'ru')


class AIService:
    def __init__(self, storage: DataStorage, l10n: LocalizationService):
        self.storage = storage
        self.l10n = l10n


class ModerationService:
    def __init__(self, bot: Bot, storage: DataStorage, l10n: LocalizationService):
        self.bot = bot
        self.storage = storage
        self.l10n = l10n


if __name__ == "__main__":
    if not Config.validate():
        exit(1)
    
    bot = SupportBot(Config.BOT_TOKEN, Config.ADMIN_CHAT_ID)
    asyncio.run(bot.run())