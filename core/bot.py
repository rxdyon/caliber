import logging
import time
import uuid
from datetime import datetime, timedelta
from typing import Optional, Dict, Any, Set

from aiogram import Bot, Dispatcher, types
from aiogram.contrib.middlewares.logging import LoggingMiddleware

from core.config import Config
from core.storage import DataStorage
from core.localization import LocalizationService
from core.ai_service import AIService
from core.moderation import ModerationService
from core.keyboards import KeyboardFactory
from models.user import UserRole
from handlers import commands, actions, callbacks, messages

class SupportBot:
    VERSION = "3.0.0"
    CODE_NAME = "ULTRA"

    def __init__(self, token: str, admin_chat: int):
        self.token = token
        self.admin_chat = admin_chat
        
        # Инициализация бота и диспетчера
        self.bot = Bot(token=token)
        self.dp = Dispatcher(self.bot)
        self.dp.middleware.setup(LoggingMiddleware())
        
        # Сервисы
        self.storage = DataStorage(Config.DATA_DIR)
        self.l10n = LocalizationService(self.storage)
        self.ai = AIService(self.storage, self.l10n)
        self.moderation = ModerationService(self.bot, self.storage, self.l10n)
        
        # Данные
        self.agents = self.storage.load(Config.AGENTS_FILE, {})
        self.invites = self.storage.load(Config.INVITES_FILE, {})
        self.pending_questions = self.storage.load(Config.TOKENS_FILE, {})
        self.prefixes = self.storage.load(Config.PREFIXES_FILE, {})
        
        # Состояния
        self.banned: Dict[int, datetime] = {}
        self.ai_users: Set[int] = set()
        self.actions: Dict[int, Any] = {}
        self.stats = {"users": set(), "messages": 0}
        self.spam: Dict[int, list] = {}
        self.active_dialogs: Dict[int, str] = {}
        self.dialog_history: Dict[str, list] = {}
        self.msg_links: Dict[int, int] = {}
        self.sent_welcome: Set[str] = set()
        self.start_time = datetime.now()
        
        # Регистрация обработчиков
        self._setup_handlers()

    def _setup_handlers(self):
        # Импортируем и регистрируем все хендлеры
        commands.register_handlers(self)
        actions.register_handlers(self)
        callbacks.register_handlers(self)
        messages.register_handlers(self)

    def _get_message(self, user_id: int, key: str, **kwargs) -> str:
        # получаем локализованные сообщения
        return self.l10n.get_text(user_id, key, **kwargs)

    def _get_keyboard(self, mode: str, user_id: int) -> types.ReplyKeyboardMarkup:
        # получаем клавиатуру
        lang = self.l10n.get_lang(user_id)
        is_agent = str(user_id) in self.agents
        return KeyboardFactory.get_keyboard(mode, lang, is_agent)

    async def send_message(self, user_id: int, key: str, 
                           keyboard: Optional[types.ReplyKeyboardMarkup] = None, 
                           **kwargs):
        # получаем локализованное сообщение только уже в обратном порядке
        try:
            text = self._get_message(user_id, key, **kwargs)
            await self.bot.send_message(
                chat_id=user_id,
                text=text,
                reply_markup=keyboard or self._get_keyboard("main", user_id),
                parse_mode="HTML"
            )
        except Exception as e:
            logging.error(f"Failed to send message to {user_id}: {e}")

    async def run(self):
        logging.info(f"Starting bot v{self.VERSION} {self.CODE_NAME}")
        try:
            await self.dp.start_polling()
        finally:
            await self.dp.storage.close()
            await self.dp.storage.wait_closed()
            await self.bot.session.close()