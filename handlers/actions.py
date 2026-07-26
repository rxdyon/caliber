import time
import uuid
import logging
from datetime import datetime, timedelta
from aiogram import types
from core.config import Config

def register_handlers(bot):
    dp = bot.dp
    storage = bot.storage
    l10n = bot.l10n
    agents = bot.agents
    pending_questions = bot.pending_questions
    active_dialogs = bot.active_dialogs
    dialog_history = bot.dialog_history
    msg_links = bot.msg_links
    actions = bot.actions
    stats = bot.stats
    banned = bot.banned
    spam = bot.spam
    invites = bot.invites
    moderation = bot.moderation
    prefixes = bot.prefixes

    async def send_admin(user_id: int, message: str, action: str, token: str = None):
        prefix = prefixes.get(action, "✦ MESSAGE")
        try:
            user = await bot.bot.get_chat(user_id)
            info = f"\n ✦ @{user.username or user.id}\n ✦ ID: {user_id}"
        except:
            info = f"\n ✦ @{user_id}\n ✦ ID: {user_id}"
        if token:
            info += f"\n ✦ Token: {token}"
        history_text = ""
        if token and token in dialog_history:
            history = dialog_history[token]
            history_text = "\n\n✦ Dialog history:\n"
            for msg in history[-5:]:
                role = "✦ User" if msg["role"] == "user" else "✦ Agent"
                history_text += f"{role}: {msg['text'][:100]}\n"
        try:
            msg = await bot.bot.send_message(
                chat_id=bot.admin_chat,
                text=f"{prefix}{info}\n\n{message}{history_text}",
                parse_mode="HTML"
            )
            for agent_id in agents:
                try:
                    await bot.bot.send_message(
                        agent_id,
                        text=f"{prefix}{info}\n\n{message}{history_text}",
                        parse_mode="HTML"
                    )
                except:
                    pass
            if action == "question":
                pending_questions[token] = {
                    "user_id": user_id,
                    "message": message,
                    "timestamp": time.strftime("%H:%M:%S")
                }
                storage.save(Config.TOKENS_FILE, pending_questions)
                active_dialogs[user_id] = token
                if token not in dialog_history:
                    dialog_history[token] = []
                dialog_history[token].append({"role": "user", "text": message})
            return msg.message_id
        except Exception as e:
            logging.error(f"Admin send error: {e}")
            return None

    @dp.message_handler(lambda msg: msg.chat.id == bot.admin_chat and str(msg.from_user.id) in agents)
    async def handle_admin_reply(message: types.Message):
        reply_text = message.text or ""
        is_agent = str(message.from_user.id) in agents
        if not is_agent:
            return
        target_user = None
        if message.reply_to_message:
            reply_id = message.reply_to_message.message_id
            if reply_id in msg_links:
                target_user = msg_links[reply_id]
        if target_user and reply_text and not reply_text.startswith("/"):
            agent_id = message.from_user.id
            agent_name = message.from_user.full_name
            current_time = time.time()
            if current_time - moderation.agent_cooldowns.get(agent_id, 0) < 7:
                await message.reply("✦ Slow down! 7 sec.", parse_mode="HTML")
                return
            moderation.agent_cooldowns[agent_id] = current_time
            token = None
            for t, data in pending_questions.items():
                if data.get("user_id") == target_user:
                    token = t
                    break
            if token:
                if token not in dialog_history:
                    dialog_history[token] = []
                dialog_history[token].append({"role": "agent", "text": reply_text})
                try:
                    reply_with_note = l10n.get_text(target_user, "support_reply", text=reply_text)
                    await bot.bot.send_message(
                        chat_id=target_user,
                        text=reply_with_note,
                        parse_mode="HTML"
                    )
                    await message.reply("✦ Reply delivered to user!")
                    try:
                        logs = storage.load(Config.LOGS_FILE, [])
                        logs.append({
                            "timestamp": time.strftime('%Y-%m-%d %H:%M:%S'),
                            "agent_id": int(agent_id),
                            "agent_name": str(agent_name).split()[0].replace("@", "").strip(),
                            "user_id": str(target_user),
                            "user_username": str(target_user),
                            "text": reply_text,
                            "method": "swipe"
                        })
                        storage.save(Config.LOGS_FILE, logs)
                    except Exception as e:
                        logging.error(f"Log error: {e}")
                except Exception as e:
                    logging.error(f"Failed to send message: {e}")
                    await message.reply("✦ Send error.")