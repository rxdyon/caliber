import os
import time
import logging
import psutil
from datetime import datetime
from aiogram import types
from core.config import Config

def register_handlers(bot):
    dp = bot.dp
    storage = bot.storage
    l10n = bot.l10n
    agents = bot.agents
    pending_questions = bot.pending_questions
    moderation = bot.moderation
    msg_links = bot.msg_links
    dialog_history = bot.dialog_history
    active_dialogs = bot.active_dialogs
    actions = bot.actions
    ai_users = bot.ai_users
    banned = bot.banned
    stats = bot.stats
    spam = bot.spam
    start_time = bot.start_time

    @dp.message_handler(commands=['lang'])
    async def cmd_lang(message: types.Message):
        if message.chat.id != bot.admin_chat:
            return
        lang = l10n.toggle_lang(message.from_user.id)
        text = l10n.get_text(message.from_user.id, "language_changed")
        text += "\n\n✦ Commands:\n✦ /rules\n✦ /role\n✦ /getagents\n✦ /ban ID reason\n✦ /kick ID reason\n✦ /mute ID reason\n✦ /warn ID reason\n✦ /unban ID\n✦ /add_agent ID role\n✦ /remove_agent ID\n✦ /getlogs\n✦ /close token\n✦ /stats\n✦ /version"
        await message.reply(text, parse_mode="HTML")

    @dp.message_handler(commands=['role'])
    async def cmd_role(message: types.Message):
        user_id = message.from_user.id
        user_id_str = str(user_id)
        all_roles = {}
        for uid, data in agents.items():
            try:
                user = await bot.bot.get_chat(int(uid))
                name = user.full_name or user.username or str(uid)
                all_roles[uid] = {
                    "role": data.get("role", "agent"),
                    "name": name
                }
            except:
                pass
        role_list = "✦ All staff in chat:\n"
        if all_roles:
            for uid, data in all_roles.items():
                role_list += f"✦ {data['name']} - {data['role'].upper()}\n"
        else:
            role_list += "✦ No staff members.\n"
        
        if user_id_str in agents:
            role = agents[user_id_str].get("role", "agent")
            role_descriptions = {
                "user": "✦ Regular user",
                "agent": "✦ Support agent",
                "manager": "✦ Manager",
                "admin": "✦ Administrator",
                "owner": "✦ Owner"
            }
            desc = role_descriptions.get(role, "✦ Unknown")
            permissions = []
            if role in ["agent", "manager", "admin", "owner"]:
                permissions.append("✦ Answer questions")
            if role in ["manager", "admin", "owner"]:
                permissions.append("✦ Manage staff")
                permissions.append("✦ Create invites")
            if role in ["admin", "owner"]:
                permissions.append("✦ Full moderation access")
            if role == "owner":
                permissions.append("✦ Full bot control")
            perms_text = "\n".join(permissions) if permissions else "✦ No special permissions"
            reply = l10n.get_text(
                user_id,
                "your_role",
                role=role.upper(),
                desc=desc,
                perms_text=perms_text,
                role_list=role_list
            )
            await message.reply(reply, parse_mode="HTML")
        else:
            reply = l10n.get_text(user_id, "no_role", role_list=role_list)
            await message.reply(reply, parse_mode="HTML")

    @dp.message_handler(commands=['rules'])
    async def cmd_rules(message: types.Message):
        rules_data = storage.load(Config.RULES_DATA_FILE, {})
        if not rules_data or "rules" not in rules_data:
            await message.reply("✦ Rules not loaded.", parse_mode="HTML")
            return
        rules_text = "✦ CHAT RULES:\n\n"
        for rule_id, rule_text in rules_data["rules"].items():
            rules_text += f"✦ [{rule_id}] {rule_text}\n\n"
        rules_text += "✦ Violating rules results in moderation."
        await message.reply(rules_text, parse_mode="HTML")

    @dp.message_handler(commands=['ban', 'kick', 'mute', 'warn', 'unban'])
    async def cmd_moderation(message: types.Message):
        user_id = message.from_user.id
        if str(user_id) not in agents or agents[str(user_id)].get("role") not in ["admin", "manager"]:
            await message.reply("✦ Access denied: Only administrators and managers.", parse_mode="HTML")
            return
        command = message.text.split()[0][1:]
        args = message.text.split()
        if len(args) < 2:
            await message.reply(f"✦ Format: /{command} ID reason\nExample: /{command} 123456789 0.1", parse_mode="HTML")
            return
        try:
            target_id = int(args[1])
            reason_id = args[2] if len(args) > 2 else None
            if not await moderation.is_user_in_chat(target_id, bot.admin_chat):
                await message.reply(f"✦ User {target_id} not found in chat!", parse_mode="HTML")
                return
            if str(target_id) in agents:
                await message.reply("✦ Cannot moderate staff members!", parse_mode="HTML")
                return
            rules_data = storage.load(Config.RULES_DATA_FILE, {})
            if reason_id and reason_id in rules_data.get("moderation_reasons", {}):
                reason_text = rules_data["moderation_reasons"][reason_id]["text"]
            else:
                reason_text = "Rule violation"
            action_map = {
                "ban": "ban",
                "kick": "kick",
                "mute": "mute",
                "warn": "warn",
                "unban": "unban"
            }
            await moderation.perform_moderation(
                chat_id=bot.admin_chat,
                user_id=target_id,
                action=action_map.get(command, command),
                reason=f"{reason_id}. {reason_text}" if reason_id else reason_text,
                moderator_id=user_id,
                agents=agents
            )
            await message.reply(
                f"✦ User {target_id} {command}ed!\n✦ Reason: {reason_id}. {reason_text}",
                parse_mode="HTML"
            )
        except ValueError:
            await message.reply("✦ Invalid ID!", parse_mode="HTML")

    @dp.message_handler(commands=['add_agent'])
    async def cmd_add_agent(message: types.Message):
        user_id = message.from_user.id
        if str(user_id) not in agents or agents[str(user_id)].get("role") not in ["admin", "manager"]:
            await message.reply("✦ Access denied: Only administrators and managers.", parse_mode="HTML")
            return
        args = message.text.split()
        if len(args) < 3:
            await message.reply("✦ Format: /add_agent ID role\nExample: /add_agent 123456789 agent", parse_mode="HTML")
            return
        try:
            target_id = int(args[1])
            role = args[2].lower()
            if role not in ["agent", "manager"]:
                await message.reply("✦ Available roles: agent, manager", parse_mode="HTML")
                return
            if str(target_id) in agents:
                await message.reply(f"✦ User {target_id} is already staff!", parse_mode="HTML")
                return
            user_role = agents.get(str(user_id), {}).get("role", "user")
            role_priority = {"user": 0, "agent": 70, "manager": 80, "admin": 90, "owner": 100}
            if role_priority.get(role, 0) > role_priority.get(user_role, 0):
                await message.reply("✦ Cannot assign role higher than your own!", parse_mode="HTML")
                return
            agents[str(target_id)] = {"role": role}
            storage.save(Config.AGENTS_FILE, agents)
            await message.reply(f"✦ User {target_id} assigned role {role}!", parse_mode="HTML")
        except ValueError:
            await message.reply("✦ Invalid ID!", parse_mode="HTML")

    @dp.message_handler(commands=['remove_agent'])
    async def cmd_remove_agent(message: types.Message):
        user_id = message.from_user.id
        if str(user_id) not in agents or agents[str(user_id)].get("role") not in ["admin", "manager"]:
            await message.reply("✦ Access denied: Only administrators and managers.", parse_mode="HTML")
            return
        args = message.text.split()
        if len(args) < 2:
            await message.reply("✦ Format: /remove_agent ID\nExample: /remove_agent 123456789", parse_mode="HTML")
            return
        try:
            target_id = int(args[1])
            if str(target_id) not in agents:
                await message.reply(f"✦ User {target_id} is not staff!", parse_mode="HTML")
                return
            target_role = agents[str(target_id)].get("role", "agent")
            user_role = agents.get(str(user_id), {}).get("role", "user")
            role_priority = {"user": 0, "agent": 70, "manager": 80, "admin": 90, "owner": 100}
            if role_priority.get(target_role, 0) >= role_priority.get(user_role, 0):
                await message.reply("✦ Cannot remove staff with equal or higher rank!", parse_mode="HTML")
                return
            del agents[str(target_id)]
            storage.save(Config.AGENTS_FILE, agents)
            await message.reply(f"✦ Staff member {target_id} removed!", parse_mode="HTML")
        except ValueError:
            await message.reply("✦ Invalid ID!", parse_mode="HTML")

    @dp.message_handler(commands=['getlogs'])
    async def cmd_getlogs(message: types.Message):
        user_id = message.from_user.id
        if str(user_id) not in agents or agents[str(user_id)].get("role") not in ["admin", "manager"]:
            await message.reply("✦ Access denied: Only administrators and managers.", parse_mode="HTML")
            return
        logs = storage.load(Config.LOGS_FILE, [])
        if not logs:
            await message.reply("✦ Logs are empty")
            return
        args = message.text.split()
        target_input = args[1].strip() if len(args) > 1 else None
        target_agent_id = None
        if target_input:
            if target_input.isdigit():
                target_agent_id = int(target_input)
            else:
                clean_in = target_input.replace("@", "").lower().strip()
                for log in logs:
                    if str(log.get("agent_name", "")).lower().strip() == clean_in:
                        target_agent_id = log.get("agent_id")
                        break
            if target_input and not target_agent_id:
                await message.reply(f"✦ Staff member {target_input} not found.")
                return
        if target_agent_id:
            agent_logs = [l for l in logs if l.get("agent_id") == target_agent_id]
            if not agent_logs:
                await message.reply("✦ Staff member hasn't replied yet.")
                return
            agent_logs = list(reversed(agent_logs))
            first_log = agent_logs[0]
            raw_name = str(first_log.get("agent_name", "")).split()[0].replace("@", "").strip()
            display_name = f'<a href="tg://user?id={target_agent_id}">@{raw_name}</a>' if not raw_name.isdigit() else f"✦ ID: {target_agent_id}"
            report = f"✦ PERSONAL REPORT: {display_name}\n"
            report += f"✦ ID: {target_agent_id} | Total replies: {len(agent_logs)}\n\n"
            report += f"✦ ACTION HISTORY:\n\n"
            for idx, log in enumerate(agent_logs[:10], 1):
                user_uid = str(log.get("user_id", "—"))
                raw_text = log.get("text", "")
                if isinstance(raw_text, list):
                    clean_text = " ".join(str(item) for item in raw_text)
                else:
                    clean_text = str(raw_text)
                report += (
                    f"{idx}. Text: {clean_text[:150]}\n"
                    f" Time: {log['timestamp']} | User: {user_uid}\n"
                    f" Method: {log['method']}\n\n"
                )
            await message.reply(report, parse_mode="HTML")
            return
        stats_dict = {}
        for log in logs:
            aid = log["agent_id"]
            if aid not in stats_dict:
                stats_dict[aid] = {"name": log["agent_name"], "id": aid, "total": 0}
            stats_dict[aid]["total"] += 1
        sorted_agents = sorted(stats_dict.values(), key=lambda x: x["total"], reverse=True)
        report = "✦ STAFF STATISTICS\n\n"
        medals = ["✦", "✦", "✦"]
        for idx, a_data in enumerate(sorted_agents, 1):
            medal = medals[idx-1] if idx <= 3 else f"{idx}"
            name_str = str(a_data.get("name", "")).strip()
            raw_name = name_str.split()[0].replace("@", "") if name_str.split() else "ID"
            aid = a_data.get("id")
            if raw_name.isdigit():
                agent_display = f"ID: {raw_name}"
            else:
                agent_display = f'<a href="tg://user?id={aid}">@{raw_name}</a>'
            report += f"{medal} {agent_display} — {a_data['total']} replies\n"
        await message.reply(report, parse_mode="HTML")

    @dp.message_handler(commands=['getagents'])
    async def cmd_getagents(message: types.Message):
        user_id = message.from_user.id
        if str(user_id) not in agents or agents[str(user_id)].get("role") not in ["admin", "manager"]:
            await message.reply("✦ Access denied: Only administrators and managers.", parse_mode="HTML")
            return
        if not agents:
            await message.reply("✦ Staff list is empty.", parse_mode="HTML")
            return
        report = "✦ STAFF LIST:\n"
        report += f"✦ Total staff: {len(agents)}\n\n"
        for idx, (agent_uid, data) in enumerate(agents.items(), 1):
            role_name = str(data.get("role", "agent")).upper()
            try:
                chat_info = await bot.bot.get_chat(int(agent_uid))
                username = chat_info.username
                if username:
                    username = f"@{username}"
                else:
                    username = f"<a href='tg://user?id={agent_uid}'>✦ Link</a>"
            except Exception:
                username = "—"
            report += f" [{idx}] Role: {role_name}\n ├── ID: {agent_uid}\n └── Username: {username}\n\n"
        await message.reply(report, parse_mode="HTML")

    @dp.message_handler(commands=['close'])
    async def cmd_close(message: types.Message):
        user_id = message.from_user.id
        if str(user_id) not in agents or agents[str(user_id)].get("role") not in ["admin", "manager"]:
            await message.reply("✦ Access denied: Only administrators and managers.", parse_mode="HTML")
            return
        args = message.text.split()
        if len(args) < 2:
            await message.reply("✦ Format: /close token\nExample: /close 995adc78", parse_mode="HTML")
            return
        token_to_close = args[1].strip()
        active_questions = storage.load(Config.TOKENS_FILE, {})
        target_token = None
        target_user = None
        for full_token, data in active_questions.items():
            if full_token.startswith(token_to_close):
                target_token = full_token
                target_user = data["user_id"]
                break
        if target_token:
            active_questions.pop(target_token, None)
            storage.save(Config.TOKENS_FILE, active_questions)
            pending_questions.clear()
            pending_questions.update(active_questions)
            if target_user in active_dialogs:
                del active_dialogs[target_user]
            if target_token in dialog_history:
                del dialog_history[target_token]
            await message.reply(f"✦ Ticket {token_to_close} closed.", parse_mode="HTML")
            try:
                await bot.bot.send_message(
                    chat_id=target_user,
                    text=l10n.get_text(target_user, "ticket_closed"),
                    parse_mode="HTML"
                )
            except:
                pass
        else:
            await message.reply("✦ Ticket not found.")

    @dp.message_handler(commands=['stats'])
    async def cmd_stats(message: types.Message):
        user_id = message.from_user.id
        if str(user_id) not in agents:
            await message.reply("✦ Access denied: Only staff members.", parse_mode="HTML")
            return
        users_count = len(stats["users"])
        sessions_count = stats["messages"]
        bans_count = len(banned)
        pending_count = len(pending_questions)
        if hasattr(bot, 'start_time'):
            delta = datetime.now() - start_time
            hours, remainder = divmod(int(delta.total_seconds()), 3600)
            minutes, seconds = divmod(remainder, 60)
            uptime = f"{delta.days}d. {hours}h. {minutes}m. {seconds}s."
        else:
            uptime = "No data"
        cpu_load = psutil.cpu_percent(interval=None)
        process = psutil.Process(os.getpid())
        ram_used = round(process.memory_info().rss / (1024 * 1024), 1)
        reply = l10n.get_text(
            user_id,
            "stats",
            users=users_count,
            sessions=sessions_count,
            bans=bans_count,
            pending=pending_count,
            cpu_load=cpu_load,
            ram_used=ram_used,
            uptime=uptime
        )
        await message.reply(reply, parse_mode="HTML")

    @dp.message_handler(commands=['version'])
    async def cmd_version(message: types.Message):
        await message.reply(l10n.get_text(message.from_user.id, "version", version=bot.VERSION, code_name=bot.CODE_NAME), parse_mode="HTML")