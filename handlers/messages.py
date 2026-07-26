# handlers/messages.py
import time
import uuid
import logging
from datetime import datetime
from aiogram import types
from core.config import Config
from core.keyboards import KeyboardFactory

def register_handlers(bot):
    dp = bot.dp
    storage = bot.storage
    l10n = bot.l10n
    ai = bot.ai
    agents = bot.agents
    pending_questions = bot.pending_questions
    active_dialogs = bot.active_dialogs
    dialog_history = bot.dialog_history
    actions = bot.actions
    ai_users = bot.ai_users
    banned = bot.banned
    stats = bot.stats
    spam = bot.spam
    moderation = bot.moderation
    msg_links = bot.msg_links
    sent_welcome = bot.sent_welcome

    async def send_admin(user_id: int, message: str, action: str, token: str = None):
        # ... (та же функция что в actions.py)
        pass

    @dp.message_handler(content_types=['text'])
    async def handle_user_message(message: types.Message):
        user_id = message.from_user.id
        text = message.text.strip() if message.text else ""
        
        # Проверка бана
        banned = {uid: expiry for uid, expiry in banned.items() if datetime.now() <= expiry}
        if user_id in banned:
            await bot.send_message(user_id, "banned_user")
            return
        
        # Проверка спама
        now = time.time()
        spam[user_id] = [t for t in spam.get(user_id, []) if now - t < Config.SPAM_WINDOW]
        if len(spam[user_id]) >= Config.SPAM_LIMIT:
            await bot.send_message(user_id, "error")
            return
        spam[user_id].append(now)
        
        stats["users"].add(user_id)
        stats["messages"] += 1
        
        # Активный диалог
        if user_id in active_dialogs:
            token = active_dialogs[user_id]
            if token in pending_questions:
                if token not in dialog_history:
                    dialog_history[token] = []
                dialog_history[token].append({"role": "user", "text": text})
                question_text = f"[CONTINUATION of dialog {token[:8]}]\n{text}"
                await send_admin(user_id, question_text, "question", token)
                await bot.bot.send_message(
                    chat_id=user_id,
                    text=l10n.get_text(user_id, "message_sent_support"),
                    parse_mode="HTML"
                )
                return
        
        # Кнопки меню
        button_commands = {
            "✦ AI SUPPORT": "ai_agent",
            "✦ ИИ-ПОДДЕРЖКА": "ai_agent",
            "❓ ASK QUESTION": "ask_question",
            "❓ ЗАДАТЬ ВОПРОС": "ask_question",
            "✦ COMPLAINT": "report_staff",
            "✦ ЖАЛОБА": "report_staff",
            "✦ REPORT BUG": "report_bug",
            "✦ БАГ-РЕПОРТ": "report_bug",
            "✦ END": "end_ai",
            "✦ ЗАВЕРШИТЬ": "end_ai",
            "✦ CANCEL": "cancel",
            "✦ ОТМЕНА": "cancel",
            "✦ ADMIN": "admin_panel",
            "✦ АДМИН": "admin_panel",
            "✦ STAFF": "manage_agents",
            "✦ ШТАТ": "manage_agents",
            "✦ MODERATE": "moderate",
            "✦ МОДЕРАЦИЯ": "moderate",
            "✦ KICK": "kick",
            "✦ КИК": "kick",
            "✦ MUTE": "mute",
            "✦ МУТ": "mute",
            "✦ WARN": "warn",
            "✦ ВАРН": "warn",
            "✦ BAN": "ban",
            "✦ БАН": "ban",
            "✦ UNBAN": "unban",
            "✦ РАЗБАН": "unban",
            "✦ BROADCAST": "broadcast",
            "✦ РАССЫЛКА": "broadcast",
            "✦ ADD": "add_agent",
            "✦ ДОБАВИТЬ": "add_agent",
            "✦ REMOVE": "remove_agent",
            "✦ УДАЛИТЬ": "remove_agent",
            "✦ INVITE": "create_invite",
            "✦ ИНВАЙТ": "create_invite",
            "✦ REPLY MENU": "response_menu",
            "✦ МЕНЮ": "response_menu",
            "✦ REPLY": "answer_user",
            "✦ ОТВЕТИТЬ": "answer_user",
            "✦ LIST": "list_questions",
            "✦ СПИСОК": "list_questions",
            "◀ BACK": "cancel",
            "◀ НАЗАД": "cancel",
            "✦ ENGLISH": "lang",
            "✦ РУССКИЙ": "lang"
        }
        
        if text.startswith("/"):
            command = text[1:].split()[0].lower()
            await bot._process_command(user_id, command, message)
            return
        
        if text in button_commands:
            await bot._process_command(user_id, button_commands[text], message)
            return
        
        if not text:
            await bot.send_message(user_id, "no_input")
            return
        
        if user_id in actions:
            action = actions[user_id]
            if isinstance(action, dict):
                action = action.get("action")
            await bot._process_action(user_id, action, text)
            return
        
        if user_id in ai_users:
            if text.lower() in {"выйти", "выход", "стоп", "exit", "stop"}:
                await bot._process_command(user_id, "end_ai", message)
            else:
                response = await ai.get_response(user_id, text)
                await bot.bot.send_message(
                    chat_id=user_id,
                    text=response,
                    reply_markup=KeyboardFactory.get_keyboard("ai", l10n.get_lang(user_id), False),
                    parse_mode="HTML"
                )
            return
        
        if text.lower() in {"начать", "привет", "продвет", "start", "hello", "hi"}:
            await bot.send_message(user_id, "welcome")
        else:
            await bot.send_message(user_id, "unknown")

    @dp.chat_member_handler()
    async def welcome_new_member(chat_member: types.ChatMemberUpdated):
        if chat_member.new_chat_member.status not in ["member", "administrator"]:
            return
        if chat_member.new_chat_member.user.id == bot.bot.id:
            return
        new_user = chat_member.new_chat_member.user
        user_id = str(new_user.id)
        user_name = new_user.full_name or new_user.username or user_id
        if user_id in sent_welcome:
            return
        sent_welcome.add(user_id)
        role_name = "USER"
        if user_id in agents:
            role_name = str(agents[user_id].get("role", "agent")).upper()
        
        welcome_text = l10n.get_text(
            int(user_id), 
            "welcome", 
            user_name=user_name, 
            user_id=user_id, 
            role_name=role_name
        )
        
        try:
            await bot.bot.send_message(
                chat_id=chat_member.chat.id,
                text=welcome_text,
                parse_mode="HTML"
            )
        except Exception as e:
            logging.error(f"Welcome error: {e}")